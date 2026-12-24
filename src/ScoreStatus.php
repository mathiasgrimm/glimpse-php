<?php

namespace MathiasGrimm\GlimpsePhp;

/**
 * Says how to read one quality score, and why it is null. Each score has its
 * own status: one can be Identical while the other is Failed.
 */
enum ScoreStatus: string
{
    /** The score is a number. */
    case Measured = 'MEASURED';

    /** No visible change was found. A PSNR is then null, an SSIMULACRA2 score is 100. */
    case Identical = 'IDENTICAL';

    /** This score cannot be measured for this image. It is null, and a retry never helps. */
    case Unsupported = 'UNSUPPORTED';

    /** The measurement of this score timed out or broke. It is null, and a retry may help. */
    case Failed = 'FAILED';
}
