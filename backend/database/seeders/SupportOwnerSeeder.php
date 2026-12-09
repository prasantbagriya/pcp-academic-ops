<?php

declare(strict_types=1);

namespace Database\Seeders;

use App\SupportDesk\Services\SupportDeskService;
use Illuminate\Database\Seeder;

final class SupportOwnerSeeder extends Seeder
{
    public function run(): void
    {
        app(SupportDeskService::class)->ensureOwnerAccount();
    }
}
