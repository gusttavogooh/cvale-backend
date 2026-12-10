<?php

namespace App\Services;

use Illuminate\Validation\ValidationException;

class ImageInput
{
    public function read(string $image, string $field = 'imageBase64', int $maxPixels = 20000000): array
    {
        if (strlen($image) > 2796248
            || ! preg_match('/\Adata:(image\/(?:png|jpeg|webp));base64,([A-Za-z0-9+\/=]+)\z/', $image, $matches)
            || ($bytes = base64_decode($matches[2], true)) === false || strlen($bytes) > 2 * 1024 * 1024
            || ($dimensions = @getimagesizefromstring($bytes)) === false || $dimensions['mime'] !== $matches[1]
            || $dimensions[0] < 1 || $dimensions[1] < 1 || $maxPixels < $dimensions[0] * $dimensions[1]) {
            throw ValidationException::withMessages([
                $field => 'Envie uma imagem PNG, JPEG ou WebP válida, de até 2 MiB e '.($maxPixels / 1000000).' megapixels.',
            ]);
        }

        return ['bytes' => $bytes, 'mime' => $dimensions['mime'], 'width' => $dimensions[0], 'height' => $dimensions[1]];
    }
}
