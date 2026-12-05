<?php

namespace App\Services;

use InvalidArgumentException;

class DecimalArithmetic
{
    public static function multiplyToScale(string $left, string $right, int $scale = 2): string
    {
        if ($scale < 0 || ! self::isDecimal($left) || ! self::isDecimal($right)) {
            throw new InvalidArgumentException('Values must be non-negative decimal strings.');
        }

        [$leftDigits, $leftScale] = self::parts($left);
        [$rightDigits, $rightScale] = self::parts($right);
        $product = self::multiplyDigits($leftDigits, $rightDigits);
        $sourceScale = $leftScale + $rightScale;
        $drop = max(0, $sourceScale - $scale);

        if ($drop === 0) {
            $rounded = $product.str_repeat('0', max(0, $scale - $sourceScale));
        } else {
            $product = str_pad($product, $drop + 1, '0', STR_PAD_LEFT);
            $keepLength = strlen($product) - $drop;
            $rounded = substr($product, 0, $keepLength);
            if ((int) $product[$keepLength] >= 5) {
                $rounded = self::addOne($rounded);
            }
        }

        $rounded = str_pad($rounded, $scale + 1, '0', STR_PAD_LEFT);
        if ($scale === 0) {
            return $rounded;
        }

        return substr($rounded, 0, -$scale).'.'.substr($rounded, -$scale);
    }

    public static function compare(string $left, string $right): int
    {
        if (! self::isDecimal($left) || ! self::isDecimal($right)) {
            throw new InvalidArgumentException('Values must be non-negative decimal strings.');
        }

        [$leftWhole, $leftFraction] = array_pad(explode('.', $left, 2), 2, '');
        [$rightWhole, $rightFraction] = array_pad(explode('.', $right, 2), 2, '');
        $leftWhole = ltrim($leftWhole, '0') ?: '0';
        $rightWhole = ltrim($rightWhole, '0') ?: '0';

        if (strlen($leftWhole) !== strlen($rightWhole)) {
            return strlen($leftWhole) <=> strlen($rightWhole);
        }

        $wholeComparison = strcmp($leftWhole, $rightWhole);
        if ($wholeComparison !== 0) {
            return $wholeComparison <=> 0;
        }

        $fractionScale = max(strlen($leftFraction), strlen($rightFraction));
        $leftFraction = str_pad($leftFraction, $fractionScale, '0');
        $rightFraction = str_pad($rightFraction, $fractionScale, '0');

        return strcmp($leftFraction, $rightFraction) <=> 0;
    }

    private static function isDecimal(string $value): bool
    {
        return preg_match('/^\d+(?:\.\d+)?$/', $value) === 1;
    }

    private static function parts(string $value): array
    {
        $pieces = explode('.', $value, 2);
        $fraction = $pieces[1] ?? '';

        return [ltrim($pieces[0].$fraction, '0') ?: '0', strlen($fraction)];
    }

    private static function multiplyDigits(string $left, string $right): string
    {
        $result = array_fill(0, strlen($left) + strlen($right), 0);
        for ($i = strlen($left) - 1; $i >= 0; $i--) {
            for ($j = strlen($right) - 1; $j >= 0; $j--) {
                $result[$i + $j + 1] += ((int) $left[$i]) * ((int) $right[$j]);
            }
        }

        for ($i = count($result) - 1; $i > 0; $i--) {
            $result[$i - 1] += intdiv($result[$i], 10);
            $result[$i] %= 10;
        }

        return ltrim(implode('', $result), '0') ?: '0';
    }

    private static function addOne(string $value): string
    {
        for ($i = strlen($value) - 1; $i >= 0; $i--) {
            if ($value[$i] !== '9') {
                $value[$i] = (string) ((int) $value[$i] + 1);

                return $value;
            }
            $value[$i] = '0';
        }

        return '1'.$value;
    }
}
