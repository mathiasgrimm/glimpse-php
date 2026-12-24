<?php

namespace MathiasGrimm\GlimpsePhp;

/**
 * Says how to read a quality score, and why a score is null.
 */
enum ScoreStatus: string
{
    /** The score is a number. */
    case Measured = 'MEASURED';

    /** There is no visible change. The PSNR is null, the SSIMULACRA2 score is 100. */
    case Identical = 'IDENTICAL';

    /** This image cannot be compared. The score is null, and a retry never helps. */
    case Unsupported = 'UNSUPPORTED';

    /** The measurement timed out or broke. The score is null, and a retry may help. */
    case Failed = 'FAILED';
}
