const MAX_AVATAR_BYTES = 20 * 1024; // Strictly <= 20 KB (20,480 bytes)

export interface CompressedAvatarResult {
  dataUrl: string;
  bytes: number;
  kb: number;
  width: number;
  height: number;
  mimeType: string;
}

function estimateBase64Bytes(dataUrl: string): number {
  const commaIdx = dataUrl.indexOf(",");
  if (commaIdx === -1) return Number.MAX_SAFE_INTEGER;
  const b64 = dataUrl.slice(commaIdx + 1);
  const padding = b64.endsWith("==") ? 2 : b64.endsWith("=") ? 1 : 0;
  return Math.floor((b64.length * 3) / 4) - padding;
}

function loadFileAsImage(file: File): Promise<HTMLImageElement> {
  return new Promise((resolve, reject) => {
    const objectUrl = URL.createObjectURL(file);
    const img = new Image();
    img.onload = () => {
      URL.revokeObjectURL(objectUrl);
      resolve(img);
    };
    img.onerror = () => {
      URL.revokeObjectURL(objectUrl);
      reject(new Error("Selected file could not be decoded as an image."));
    };
    img.src = objectUrl;
  });
}

function drawSquareAvatar(img: HTMLImageElement, targetSize: number): HTMLCanvasElement {
  const canvas = document.createElement("canvas");
  canvas.width = targetSize;
  canvas.height = targetSize;
  const ctx = canvas.getContext("2d");
  if (!ctx) {
    throw new Error("Canvas image processing unavailable in this browser.");
  }

  // Center-crop square so face/portrait fills the circular avatar cleanly
  const srcW = img.naturalWidth || img.width;
  const srcH = img.naturalHeight || img.height;
  const side = Math.min(srcW, srcH);
  const sx = Math.max(0, Math.floor((srcW - side) / 2));
  const sy = Math.max(0, Math.floor((srcH - side) / 2));

  ctx.fillStyle = "#ffffff";
  ctx.fillRect(0, 0, targetSize, targetSize);
  ctx.imageSmoothingEnabled = true;
  ctx.imageSmoothingQuality = "high";
  ctx.drawImage(img, sx, sy, side, side, 0, 0, targetSize, targetSize);
  return canvas;
}

/**
 * Resize and compress any user-picked JPEG/PNG/WebP portrait down strictly under 20 KB (<= 20,480 bytes).
 */
export async function compressAvatarUnder20Kb(file: File): Promise<CompressedAvatarResult> {
  if (!file.type.startsWith("image/")) {
    throw new Error("Please select a valid image file (JPG, PNG, or WebP).");
  }

  const img = await loadFileAsImage(file);
  const sizes = [220, 180, 144, 112, 88, 72];
  const qualities = [0.78, 0.65, 0.52, 0.4, 0.3, 0.22];
  const mimes = ["image/webp", "image/jpeg"];

  let bestCandidate: CompressedAvatarResult | null = null;

  for (const size of sizes) {
    const canvas = drawSquareAvatar(img, size);
    for (const mime of mimes) {
      for (const quality of qualities) {
        const dataUrl = canvas.toDataURL(mime, quality);
        const actualMime = dataUrl.slice(5, dataUrl.indexOf(";")) || mime;
        if (!["image/webp", "image/jpeg", "image/png"].includes(actualMime)) {
          continue;
        }
        const bytes = estimateBase64Bytes(dataUrl);
        if (!bestCandidate || bytes < bestCandidate.bytes) {
          bestCandidate = {
            dataUrl,
            bytes,
            kb: Number((bytes / 1024).toFixed(1)),
            width: size,
            height: size,
            mimeType: actualMime,
          };
        }
        if (bytes <= MAX_AVATAR_BYTES) {
          return {
            dataUrl,
            bytes,
            kb: Number((bytes / 1024).toFixed(1)),
            width: size,
            height: size,
            mimeType: actualMime,
          };
        }
      }
    }
  }

  if (bestCandidate && bestCandidate.bytes <= MAX_AVATAR_BYTES) {
    return bestCandidate;
  }

  throw new Error(
    bestCandidate
      ? `Image could not be compressed under 20 KB (smallest attempt was ${bestCandidate.kb} KB). Try a simpler headshot.`
      : "Image could not be compressed under 20 KB."
  );
}
