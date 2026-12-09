<?php

namespace App\Services;

use InvalidArgumentException;

class DecimalMathService
{
    public function multiply(string $left, string $right, int $scale = 2): string
    {
        if ($scale < 0 || $scale > 18) {
            throw new InvalidArgumentException('Decimal scale must be between 0 and 18.');
        }

        [$leftDigits, $leftScale] = $this->parts($left);
        [$rightDigits, $rightScale] = $this->parts($right);

        $product = $this->multiplyIntegers($leftDigits, $rightDigits);
        $productScale = $leftScale + $rightScale;

        if ($productScale > $scale) {
            $drop = $productScale - $scale;
            $padded = str_pad($product, $drop + 1, '0', STR_PAD_LEFT);
            $keptLength = strlen($padded) - $drop;
            $kept = substr($padded, 0, $keptLength);
            $discarded = substr($padded, $keptLength);

            if ((int) $discarded[0] >= 5) {
                $kept = $this->addOne($kept);
            }

            $product = $kept;
        } elseif ($productScale < $scale) {
            $product .= str_repeat('0', $scale - $productScale);
        }

        return $this->formatScaledDigits($product, $scale);
    }

    public function toFixed(string $value, int $scale): string
    {
        return $this->multiply($value, '1', $scale);
    }

    public function compare(string $left, string $right): int
    {
        [$leftDigits, $leftScale] = $this->parts($left);
        [$rightDigits, $rightScale] = $this->parts($right);
        $scale = max($leftScale, $rightScale);

        $leftDigits = ltrim($leftDigits.str_repeat('0', $scale - $leftScale), '0') ?: '0';
        $rightDigits = ltrim($rightDigits.str_repeat('0', $scale - $rightScale), '0') ?: '0';

        if (strlen($leftDigits) !== strlen($rightDigits)) {
            return strlen($leftDigits) <=> strlen($rightDigits);
        }

        return strcmp($leftDigits, $rightDigits) <=> 0;
    }

    public function formatThousands(string $value, int $scale = 2): string
    {
        $fixed = $this->toFixed($value, $scale);
        [$whole, $fraction] = array_pad(explode('.', $fixed, 2), 2, '');
        $whole = preg_replace('/\B(?=(\d{3})+(?!\d))/', ',', $whole) ?? $whole;

        return $scale === 0 ? $whole : $whole.'.'.$fraction;
    }

    /**
     * @return array{0: string, 1: int}
     */
    private function parts(string $value): array
    {
        $value = trim($value);

        if (! preg_match('/^(\d+)(?:\.(\d+))?$/D', $value, $matches)) {
            throw new InvalidArgumentException('Value must be a non-negative decimal string.');
        }

        $whole = ltrim($matches[1], '0');
        $whole = $whole === '' ? '0' : $whole;
        $fraction = $matches[2] ?? '';
        $digits = ltrim($whole.$fraction, '0');

        return [$digits === '' ? '0' : $digits, strlen($fraction)];
    }

    private function multiplyIntegers(string $left, string $right): string
    {
        if ($left === '0' || $right === '0') {
            return '0';
        }

        $leftLength = strlen($left);
        $rightLength = strlen($right);
        $digits = array_fill(0, $leftLength + $rightLength, 0);

        for ($i = $leftLength - 1; $i >= 0; $i--) {
            for ($j = $rightLength - 1; $j >= 0; $j--) {
                $digits[$i + $j + 1] += ((int) $left[$i]) * ((int) $right[$j]);
            }
        }

        for ($index = count($digits) - 1; $index > 0; $index--) {
            $carry = intdiv($digits[$index], 10);
            $digits[$index] %= 10;
            $digits[$index - 1] += $carry;
        }

        return ltrim(implode('', $digits), '0') ?: '0';
    }

    private function addOne(string $digits): string
    {
        for ($index = strlen($digits) - 1; $index >= 0; $index--) {
            if ($digits[$index] !== '9') {
                $digits[$index] = (string) ((int) $digits[$index] + 1);

                return $digits;
            }

            $digits[$index] = '0';
        }

        return '1'.$digits;
    }

    private function formatScaledDigits(string $digits, int $scale): string
    {
        if ($scale === 0) {
            return $digits;
        }

        $digits = str_pad($digits, $scale + 1, '0', STR_PAD_LEFT);
        $whole = substr($digits, 0, -$scale);
        $fraction = substr($digits, -$scale);

        return $whole.'.'.$fraction;
    }
}
