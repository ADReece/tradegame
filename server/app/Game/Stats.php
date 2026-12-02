<?php

namespace App\Game;

/** Small statistics helpers for checking drop rates against their odds. */
final class Stats
{
    /**
     * Chi-square goodness of fit. $observed and $expected are counts in the
     * same order. Returns [statistic, degrees of freedom, p-value]; the
     * p-value is the chance of a spread at least this uneven if the odds are right.
     *
     * @param  list<float|int>  $observed
     * @param  list<float|int>  $expected
     * @return array{0: float, 1: int, 2: float}
     */
    public static function chiSquare(array $observed, array $expected): array
    {
        $chi = 0.0;
        $df = -1;
        foreach ($expected as $i => $e) {
            if ($e <= 0) {
                continue;
            }
            $chi += (($observed[$i] ?? 0) - $e) ** 2 / $e;
            $df++;
        }

        return $df < 1 ? [0.0, 0, 1.0] : [$chi, $df, self::chiSquareP($chi, $df)];
    }

    /** Upper tail of the chi-square distribution: P(X >= $x) with $df degrees of freedom. */
    public static function chiSquareP(float $x, int $df): float
    {
        if ($x <= 0 || $df < 1) {
            return 1.0;
        }

        return max(0.0, min(1.0, self::gammaQ($df / 2, $x / 2)));
    }

    /** Regularised upper incomplete gamma function Q(a, x). */
    public static function gammaQ(float $a, float $x): float
    {
        if ($x < $a + 1) {
            // Series for P(a, x), then Q = 1 - P.
            $sum = $del = 1 / $a;
            $ap = $a;
            for ($n = 0; $n < 500; $n++) {
                $ap++;
                $del *= $x / $ap;
                $sum += $del;
                if (abs($del) < abs($sum) * 1e-12) {
                    break;
                }
            }

            return 1 - $sum * exp(-$x + $a * log($x) - self::lnGamma($a));
        }
        // Continued fraction for Q(a, x) (modified Lentz).
        $tiny = 1e-300;
        $b = $x + 1 - $a;
        $c = 1 / $tiny;
        $d = 1 / $b;
        $h = $d;
        for ($i = 1; $i < 500; $i++) {
            $an = -$i * ($i - $a);
            $b += 2;
            $d = $an * $d + $b;
            $d = abs($d) < $tiny ? $tiny : $d;
            $c = $b + $an / $c;
            $c = abs($c) < $tiny ? $tiny : $c;
            $d = 1 / $d;
            $del = $d * $c;
            $h *= $del;
            if (abs($del - 1) < 1e-12) {
                break;
            }
        }

        return exp(-$x + $a * log($x) - self::lnGamma($a)) * $h;
    }

    /** ln Γ(x), Lanczos approximation. */
    public static function lnGamma(float $x): float
    {
        $g = [76.18009172947146, -86.50532032941677, 24.01409824083091, -1.231739572450155, 0.1208650973866179e-2, -0.5395239384953e-5];
        $y = $x;
        $tmp = $x + 5.5;
        $tmp -= ($x + 0.5) * log($tmp);
        $ser = 1.000000000190015;
        foreach ($g as $c) {
            $ser += $c / ++$y;
        }

        return -$tmp + log(2.5066282746310005 * $ser / $x);
    }
}
