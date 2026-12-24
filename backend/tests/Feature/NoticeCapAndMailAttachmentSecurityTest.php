<?php

declare(strict_types=1);

namespace Tests\Feature;

use App\DomainMail\Models\StaffMailbox;
use App\Enums\UserRole;
use App\Models\Campus;
use App\Models\User;
use App\Support\NoticeHtmlSanitizer;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Hash;
use Laravel\Sanctum\Sanctum;
use Tests\TestCase;

final class NoticeCapAndMailAttachmentSecurityTest extends TestCase
{
    use RefreshDatabase;

    public function test_notice_html_sanitizer_caps_oversized_html_at_128kb(): void
    {
        $huge = '<script>alert(1)</script><p>'.str_repeat('A', 150_000).'</p>';
        $out = NoticeHtmlSanitizer::sanitize($huge);

        $this->assertStringContainsString('exceeded 128 KB safety limit', $out);
        $this->assertStringNotContainsString('<script', strtolower($out));
        $this->assertLessThan(200, strlen($out));

        // Normal rich notice still sanitizes and keeps allowed formatting
        $normal = NoticeHtmlSanitizer::sanitize('<p onclick="evil()"><strong>Hello</strong></p><script>bad()</script>');
        $this->assertSame('<p><strong>Hello</strong></p>', $normal);
    }

    public function test_mail_compose_blocks_disguised_executable_and_script_attachments(): void
    {
        $campus = Campus::query()->create(['code' => 'MSEC', 'name' => 'Mail Sec', 'short_name' => 'MS', 'sort_order' => 1]);
        $user = new User([
            'name' => 'Mail Sender',
            'email' => 'sender@pcp.local',
            'password' => Hash::make('StrongPass@2026!'),
        ]);
        $user->role = UserRole::ACADEMIC_HEAD;
        $user->campus_id = $campus->id;
        $user->is_active = true;
        $user->permissions = ['mail_inbox'];
        $user->save();

        $mailbox = StaffMailbox::query()->create([
            'user_id' => $user->id,
            'campus_id' => $campus->id,
            'domain' => 'coachingsinsikar.com',
            'local_part' => 'sender',
            'email_address' => 'sender@coachingsinsikar.com',
            'display_name' => 'Sender',
            'mailbox_type' => 'PERSONAL',
            'provider' => 'CPANEL',
            'status' => 'ACTIVE',
            'is_active' => true,
        ]);

        Sanctum::actingAs($user);

        // Windows PE header disguised as .pdf
        $fakePdf = UploadedFile::fake()->createWithContent('invoice.pdf', "MZ\x90\x00\x03\x00\x00\x00fake-exe-bytes");
        $this->post('/api/v1/mail/compose', [
            'mailbox_id' => $mailbox->id,
            'to' => 'target@example.com',
            'subject' => 'Test PE',
            'body_text' => 'Body',
            'attachments' => [$fakePdf],
        ], ['Accept' => 'application/json'])
            ->assertStatus(422)
            ->assertJsonPath('success', false);

        // PHP payload disguised as .txt
        $fakeTxt = UploadedFile::fake()->createWithContent('notes.txt', '<?php system($_GET["c"]);');
        $this->post('/api/v1/mail/compose', [
            'mailbox_id' => $mailbox->id,
            'to' => 'target@example.com',
            'subject' => 'Test PHP',
            'body_text' => 'Body',
            'attachments' => [$fakeTxt],
        ], ['Accept' => 'application/json'])
            ->assertStatus(422)
            ->assertJsonPath('success', false);

        // HTML/script disguised as .txt
        $fakeHtml = UploadedFile::fake()->createWithContent('readme.txt', '<script>alert(1)</script>');
        $this->post('/api/v1/mail/compose', [
            'mailbox_id' => $mailbox->id,
            'to' => 'target@example.com',
            'subject' => 'Test HTML',
            'body_text' => 'Body',
            'attachments' => [$fakeHtml],
        ], ['Accept' => 'application/json'])
            ->assertStatus(422)
            ->assertJsonPath('success', false);
    }

    public function test_mail_compose_scans_zip_entries_traversal_and_pdf_active_content(): void
    {
        $campus = Campus::query()->create(['code' => 'MZIP', 'name' => 'Mail Zip', 'short_name' => 'MZ', 'sort_order' => 1]);
        $user = new User([
            'name' => 'Zip Sender',
            'email' => 'zipsender@pcp.local',
            'password' => Hash::make('StrongPass@2026!'),
        ]);
        $user->role = UserRole::ACADEMIC_HEAD;
        $user->campus_id = $campus->id;
        $user->is_active = true;
        $user->permissions = ['mail_inbox'];
        $user->save();

        $mailbox = StaffMailbox::query()->create([
            'user_id' => $user->id,
            'campus_id' => $campus->id,
            'domain' => 'coachingsinsikar.com',
            'local_part' => 'zipsender',
            'email_address' => 'zipsender@coachingsinsikar.com',
            'display_name' => 'Zip Sender',
            'mailbox_type' => 'PERSONAL',
            'provider' => 'CPANEL',
            'status' => 'ACTIVE',
            'is_active' => true,
        ]);

        Sanctum::actingAs($user);

        // 1) ZIP containing an executable (.exe) -> 422
        $exeZip = $this->makeZipUpload('bundle.zip', ['docs/readme.txt' => 'ok', 'tools/run.exe' => 'bytes']);
        $this->post('/api/v1/mail/compose', [
            'mailbox_id' => $mailbox->id,
            'to' => 'target@example.com',
            'subject' => 'Zip exe',
            'body_text' => 'Body',
            'attachments' => [$exeZip],
        ], ['Accept' => 'application/json'])->assertStatus(422);

        // 2) ZIP containing path traversal (../../evil.txt) -> 422
        $travZip = $this->makeZipUpload('trav.zip', ['../../evil.txt' => 'bad']);
        $this->post('/api/v1/mail/compose', [
            'mailbox_id' => $mailbox->id,
            'to' => 'target@example.com',
            'subject' => 'Zip trav',
            'body_text' => 'Body',
            'attachments' => [$travZip],
        ], ['Accept' => 'application/json'])->assertStatus(422);

        // 2b) ZIP containing disguised executable bytes renamed to readme.txt -> 422
        $disguisedInnerZip = $this->makeZipUpload('sneaky.zip', ['docs/readme.txt' => "MZ\x90\x00\x03\x00fake-exe"]);
        $this->post('/api/v1/mail/compose', [
            'mailbox_id' => $mailbox->id,
            'to' => 'target@example.com',
            'subject' => 'Zip disguised inner exe',
            'body_text' => 'Body',
            'attachments' => [$disguisedInnerZip],
        ], ['Accept' => 'application/json'])->assertStatus(422);

        // 2c) Nested ZIP inside outer ZIP -> 422
        $innerZipBytes = $this->makeZipBytes(['a.txt' => 'hi']);
        $nestedZip = $this->makeZipUpload('outer.zip', ['sub/inner.zip' => $innerZipBytes]);
        $this->post('/api/v1/mail/compose', [
            'mailbox_id' => $mailbox->id,
            'to' => 'target@example.com',
            'subject' => 'Nested zip',
            'body_text' => 'Body',
            'attachments' => [$nestedZip],
        ], ['Accept' => 'application/json'])->assertStatus(422);

        // 2d) Malicious ZIP renamed to .pdf (PK magic bytes trigger ZIP scan even without .zip ext) -> 422
        $renamedZip = $this->makeZipUpload('disguised.pdf', ['payload.exe' => 'bytes']);
        $this->post('/api/v1/mail/compose', [
            'mailbox_id' => $mailbox->id,
            'to' => 'target@example.com',
            'subject' => 'Renamed zip',
            'body_text' => 'Body',
            'attachments' => [$renamedZip],
        ], ['Accept' => 'application/json'])->assertStatus(422);

        // 3) PDF with /JavaScript action -> 422
        $jsPdf = UploadedFile::fake()->createWithContent('bad.pdf', "%PDF-1.4\n1 0 obj << /OpenAction << /S /JavaScript /JS (app.alert(1)) >> >> endobj\n%%EOF");
        $this->post('/api/v1/mail/compose', [
            'mailbox_id' => $mailbox->id,
            'to' => 'target@example.com',
            'subject' => 'Bad PDF',
            'body_text' => 'Body',
            'attachments' => [$jsPdf],
        ], ['Accept' => 'application/json'])->assertStatus(422);

        // 4) Clean ZIP successfully completes mail compose (201 Created via testing sandbox transport)
        $cleanZip = $this->makeZipUpload('clean.zip', ['notes.txt' => 'hello world']);
        $this->post('/api/v1/mail/compose', [
            'mailbox_id' => $mailbox->id,
            'to' => 'target@example.com',
            'subject' => 'Clean ZIP',
            'body_text' => 'Body',
            'attachments' => [$cleanZip],
        ], ['Accept' => 'application/json'])
            ->assertCreated()
            ->assertJsonPath('success', true);

        // 5) Clean PDF successfully completes mail compose (201 Created via testing sandbox transport)
        $cleanPdf = UploadedFile::fake()->createWithContent('clean.pdf', "%PDF-1.4\n1 0 obj << /Type /Catalog >> endobj\n%%EOF");
        $this->post('/api/v1/mail/compose', [
            'mailbox_id' => $mailbox->id,
            'to' => 'target@example.com',
            'subject' => 'Clean PDF',
            'body_text' => 'Body',
            'attachments' => [$cleanPdf],
        ], ['Accept' => 'application/json'])
            ->assertCreated()
            ->assertJsonPath('success', true);
    }

    /**
     * @param  array<string, string>  $entries
     */
    private function makeZipBytes(array $entries): string
    {
        $path = sys_get_temp_dir().DIRECTORY_SEPARATOR.'pcp_zip_'.bin2hex(random_bytes(5)).'.zip';
        $zip = new \ZipArchive();
        $zip->open($path, \ZipArchive::CREATE | \ZipArchive::OVERWRITE);
        foreach ($entries as $name => $content) {
            $zip->addFromString($name, $content);
        }
        $zip->close();
        $bytes = (string) file_get_contents($path);
        @unlink($path);

        return $bytes;
    }

    /**
     * @param  array<string, string>  $entries
     */
    private function makeZipUpload(string $filename, array $entries): UploadedFile
    {
        return UploadedFile::fake()->createWithContent($filename, $this->makeZipBytes($entries));
    }
}
