<?php

namespace MathiasGrimm\GlimpsePhp;

final readonly class ImageResult
{
    /**
     * @param  float|null  $psnr  Peak signal-to-noise ratio in decibels between the
     *                            input and the output, returned by optimize and convert.
     *                            Higher means closer to the input. Null when there is
     *                            no visible change, when there is no measurement, or
     *                            when the API does not send the field (resize,
     *                            thumbnail). $psnrStatus tells these cases apart.
     * @param  float|null  $ssimulacra2  SSIMULACRA2 score between the input and the
     *                                   output, returned by optimize and convert. 100
     *                                   means no visible change, about 90 is very hard
     *                                   to tell apart, 70 is high quality. It can go
     *                                   below 0. Null when there is no measurement or
     *                                   when the API does not send the field.
     *                                   $ssimulacra2Status tells these cases apart.
     * @param  ScoreStatus|null  $psnrStatus  How to read $psnr. Null when the API does
     *                                        not send a status (resize, thumbnail, an
     *                                        older API), or sends one that this version
     *                                        does not know.
     * @param  ScoreStatus|null  $ssimulacra2Status  How to read $ssimulacra2. Null in
     *                                               the same cases as $psnrStatus.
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
        public ?ScoreStatus $psnrStatus = null,
        public ?ScoreStatus $ssimulacra2Status = null,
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
            psnrStatus: self::scoreStatus(data_get($data, 'psnr_status')),
            ssimulacra2Status: self::scoreStatus(data_get($data, 'ssimulacra2_status')),
        );
    }

    /**
     * Anything but a known status is null, so a newer API never breaks this version.
     */
    private static function scoreStatus(mixed $status): ?ScoreStatus
    {
        return is_string($status) ? ScoreStatus::tryFrom($status) : null;
    }
}
