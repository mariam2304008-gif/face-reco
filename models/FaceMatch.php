<?php
declare(strict_types=1);

/**
 * Face matching math used by api/face_verify.php.
 * Same cosine score and threshold as enrollment (api/enroll_face.php, COSINE_THRESHOLD in api/common.php)
 * and the same 0-99.9 similarity scale as match_embeddings() in python/face_service.py.
 */
final class FaceMatch
{
    // "3D Liveness Detection" (System Settings): across the frames of one scan a real face shows small
    // movements, a printed photo or a phone screen held still does not. Starting values: tune them on the
    // real cameras (raise them if a still photo gets through, lower them if real students are refused).
    public const MIN_YAW_SHIFT  = 0.015;   // head turn, same unit as "yaw" in face_service.py
    public const MIN_ROLL_SHIFT = 0.8;     // head tilt in degrees
    public const MIN_SIZE_SHIFT = 0.006;   // face width / image width (leaning closer or further)

    public static function cosine(array $a, array $b): float
    {
        if (count($a) === 0 || count($a) !== count($b)) {
            return 0.0;
        }
        $dot = $na = $nb = 0.0;
        foreach (array_values($a) as $i => $v) {
            $w = (float)$b[$i];
            $dot += $v * $w;
            $na  += $v * $v;
            $nb  += $w * $w;
        }
        return $dot / (sqrt($na) * sqrt($nb) + 1e-12);
    }

    /** 0 - 99.9 %, the same scale as match_embeddings() in python/face_service.py. */
    public static function similarity(float $cosine): float
    {
        return round(max(0.0, min(99.9, $cosine / 0.65 * 100.0)), 1);
    }

    /**
     * @param array $poses one entry per frame: the "debug" values of face_service.py check (yaw, roll, size_frac)
     */
    public static function hasMicroMovement(array $poses): bool
    {
        if (count($poses) < 2) {
            return false;
        }
        $spread = static function (string $key) use ($poses): float {
            $values = array_map(static fn(array $pose): float => (float)($pose[$key] ?? 0), $poses);
            return max($values) - min($values);
        };
        return $spread('yaw') >= self::MIN_YAW_SHIFT
            || $spread('roll') >= self::MIN_ROLL_SHIFT
            || $spread('size_frac') >= self::MIN_SIZE_SHIFT;
    }
}
