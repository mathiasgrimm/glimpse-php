<?php

namespace MathiasGrimm\GlimpsePhp;

final readonly class ImageResult
{
    /**
     * @param  float|null  $psnr  Peak signal-to-noise ratio in decibels between the
     *                            input and the output, returned by optimize and convert.
     *                            Higher means closer to the input. Null when the API
     *                            does not send the field (resize, thumbnail) or when
     *                            the loss cannot be measured.
     * @param  float|null  $ssimulacra2  SSIMULACRA2 score between the input and the
     *                                   output, returned by optimize and convert. 100
     *                                   means identical, about 90 is very hard to tell
     *                                   apart, 70 is high quality. It can go below 0.
     *                                   Null when the API does not send the field or
     *                                   cannot measure it, for example for animations.
     */
    public function __construct(
        public string $bytes,
        public string $format,
        public string $mimeType,
        public int $size,
        public int $width,
        public int $height,
        public ?float $psnr = null,
        public ?float $ssimulacra2 = null,
    ) {}

    /**
     * @param  array<string, mixed>  $data
     */
    public static function fromResponse(array $data): self
    {
        $psnr = data_get($data, 'psnr');
        $ssimulacra2 = data_get($data, 'ssimulacra2');

        return new self(
            bytes: (string) base64_decode((string) data_get($data, 'output.data'), true),
            format: (string) data_get($data, 'format'),
            mimeType: (string) data_get($data, 'mime_type'),
            size: (int) data_get($data, 'size'),
            width: (int) data_get($data, 'width'),
            height: (int) data_get($data, 'height'),
            psnr: $psnr === null ? null : (float) $psnr,
            ssimulacra2: $ssimulacra2 === null ? null : (float) $ssimulacra2,
        );
    }
}
