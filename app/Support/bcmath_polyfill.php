<?php

// Polyfill fungsi bcmath untuk lingkungan yang tidak memiliki ekstensi bcmath
// (mis. PHP CLI lokal tanpa bcmath.ini). Menggunakan aritmetika integer ter-skala
// (scaled integer arithmetic dengan intdiv / PHP_ROUND_HALF_UP) untuk menjaga
// presisi floating-point pada skala desimal POS & BOM/resep (hingga 4-8 desimal).
// Polyfill ini HANYA aktif bila ekstensi bcmath benar-benar tidak tersedia.

if (! function_exists('bc_num')) {
    /**
     * Normalize an arbitrary numeric input into a guaranteed numeric-string for BCMath operations.
     *
     * @return numeric-string
     */
    function bc_num(mixed $value, string $default = '0.00'): string
    {
        if (is_int($value)) {
            return (string) $value;
        }

        if (is_float($value)) {
            $formatted = sprintf('%.8F', $value);
            $trimmed = rtrim(rtrim($formatted, '0'), '.');

            return ($trimmed !== '' && is_numeric($trimmed)) ? $trimmed : '0.00';
        }

        if (is_string($value)) {
            $trimmed = trim($value);
            if ($trimmed !== '' && is_numeric($trimmed)) {
                return $trimmed;
            }
        }

        $def = trim($default);

        return ($def !== '' && is_numeric($def)) ? $def : '0.00';
    }
}

if (! extension_loaded('bcmath')) {
    if (! function_exists('_bc_parse')) {
        /**
         * @return array{0: int, 1: string, 2: string}
         */
        function _bc_parse(string $number): array
        {
            $number = trim($number);
            if ($number === '' || ! preg_match('/^([+-]?)(\d*)(?:\.(\d*))?$/', $number, $m)) {
                throw new ValueError("bcmath: nilai numerik tidak valid: '{$number}'");
            }
            $sign = $m[1] === '-' ? -1 : 1;
            $int = $m[2] === '' ? '0' : ltrim($m[2], '0');
            if ($int === '') {
                $int = '0';
            }
            $frac = $m[3] ?? '';

            return [$sign, $int, $frac];
        }

        /**
         * @return numeric-string
         */
        function _bc_format(int $sign, string $digits, int $dec, int $scale): string
        {
            $scale = max(0, $scale);

            if ($dec > $scale) {
                // Skala dipotong dengan pembulatan PHP_ROUND_HALF_UP
                $drop = $dec - $scale;
                $len = strlen($digits);
                if ($len <= $drop) {
                    $remStr = str_pad($digits, $drop, '0', STR_PAD_LEFT);
                    $keepStr = '0';
                } else {
                    $keepStr = substr($digits, 0, $len - $drop);
                    $remStr = substr($digits, $len - $drop);
                }

                $firstDrop = (int) $remStr[0];
                if ($firstDrop >= 5) {
                    // Bulatkan ke atas
                    $keepLen = strlen($keepStr);
                    $carry = 1;
                    $keepChars = str_split($keepStr);
                    for ($k = $keepLen - 1; $k >= 0 && $carry > 0; $k--) {
                        $digitVal = (int) $keepChars[$k] + $carry;
                        if ($digitVal >= 10) {
                            $keepChars[$k] = (string) ($digitVal - 10);
                            $carry = 1;
                        } else {
                            $keepChars[$k] = (string) $digitVal;
                            $carry = 0;
                        }
                    }
                    if ($carry > 0) {
                        array_unshift($keepChars, '1');
                    }
                    $digits = implode('', $keepChars);
                } else {
                    $digits = $keepStr;
                }
                $dec = $scale;
            } elseif ($dec < $scale) {
                $digits .= str_repeat('0', $scale - $dec);
                $dec = $scale;
            }

            if ($dec === 0) {
                $clean = ltrim($digits, '0');
                if ($clean === '') {
                    return '0';
                }

                $out = ($sign === -1 ? '-' : '').$clean;

                return is_numeric($out) ? $out : '0';
            }

            $len = strlen($digits);
            if ($len <= $dec) {
                $intPart = '0';
                $fracPart = str_pad($digits, $dec, '0', STR_PAD_LEFT);
            } else {
                $intPart = substr($digits, 0, $len - $dec);
                $fracPart = substr($digits, $len - $dec);
            }

            $intClean = ltrim($intPart, '0');
            if ($intClean === '') {
                $intClean = '0';
            }

            if ($intClean === '0' && ltrim($fracPart, '0') === '') {
                $sign = 1;
            }

            $out = ($sign === -1 ? '-' : '').$intClean.'.'.$fracPart;

            return is_numeric($out) ? $out : '0.00';
        }

        function _bc_str_mul(string $n1, string $n2): string
        {
            $len1 = strlen($n1);
            $len2 = strlen($n2);
            $res = array_fill(0, $len1 + $len2, 0);
            for ($i = $len1 - 1; $i >= 0; $i--) {
                $d1 = (int) $n1[$i];
                for ($j = $len2 - 1; $j >= 0; $j--) {
                    $sum = $d1 * (int) $n2[$j] + $res[$i + $j + 1];
                    $res[$i + $j + 1] = $sum % 10;
                    $res[$i + $j] += intdiv($sum, 10);
                }
            }
            $out = ltrim(implode('', $res), '0');

            return $out === '' ? '0' : $out;
        }

        /**
         * Penjumlahan dua string digit non-negatif (tanpa batas PHP_INT_MAX).
         */
        function _bc_str_add(string $n1, string $n2): string
        {
            $i = strlen($n1) - 1;
            $j = strlen($n2) - 1;
            $carry = 0;
            $out = '';
            while ($i >= 0 || $j >= 0 || $carry > 0) {
                $sum = $carry;
                if ($i >= 0) {
                    $sum += (int) $n1[$i--];
                }
                if ($j >= 0) {
                    $sum += (int) $n2[$j--];
                }
                $out = ($sum % 10).$out;
                $carry = intdiv($sum, 10);
            }
            $out = ltrim($out, '0');

            return $out === '' ? '0' : $out;
        }

        /**
         * Pengurangan $n1 - $n2 untuk digit non-negatif dengan syarat $n1 >= $n2.
         *
         * @return array{0: int, 1: string} [sign(-1|1), magnitude]
         */
        function _bc_str_sub(string $n1, string $n2): array
        {
            $cmp = _bc_str_cmp($n1, $n2);
            if ($cmp === 0) {
                return [1, '0'];
            }
            if ($cmp < 0) {
                [$s, $mag] = _bc_str_sub($n2, $n1);

                return [-1, $mag];
            }
            $i = strlen($n1) - 1;
            $j = strlen($n2) - 1;
            $borrow = 0;
            $out = '';
            while ($i >= 0) {
                $d1 = (int) $n1[$i] - $borrow;
                $d2 = $j >= 0 ? (int) $n2[$j] : 0;
                if ($d1 < $d2) {
                    $d1 += 10;
                    $borrow = 1;
                } else {
                    $borrow = 0;
                }
                $out = ($d1 - $d2).$out;
                $i--;
                $j--;
            }
            $out = ltrim($out, '0');

            return [1, $out === '' ? '0' : $out];
        }

        /**
         * Perbandingan dua string digit non-negatif (-1, 0, 1).
         */
        function _bc_str_cmp(string $n1, string $n2): int
        {
            $n1 = ltrim($n1, '0');
            $n2 = ltrim($n2, '0');
            $n1 = $n1 === '' ? '0' : $n1;
            $n2 = $n2 === '' ? '0' : $n2;
            $l1 = strlen($n1);
            $l2 = strlen($n2);
            if ($l1 !== $l2) {
                return $l1 <=> $l2;
            }

            return strcmp($n1, $n2) <=> 0;
        }

        /**
         * Pembagian string digit non-negatif dengan truncation, dipakai oleh bcdiv().
         * Binary long division — bebas dari batas int/float PHP.
         *
         * @return string digit quotient (tanpa leading zero)
         */
        function _bc_str_div(string $num, string $den): string
        {
            if ($den === '0') {
                throw new DivisionByZeroError('Division by zero');
            }
            $n = ltrim($num, '0');
            $n = $n === '' ? '0' : $n;
            if (_bc_str_cmp($n, $den) < 0) {
                return '0';
            }
            $rem = '0';
            $out = '';
            $len = strlen($n);
            for ($i = 0; $i < $len; $i++) {
                $rem = ltrim($rem.$n[$i], '0');
                $rem = $rem === '' ? '0' : $rem;
                $digit = 0;
                // Cari digit terbesar (0..9) sehingga den*digit <= rem
                for ($k = 9; $k > 0; $k--) {
                    if (_bc_str_cmp(_bc_str_mul($den, (string) $k), $rem) <= 0) {
                        $digit = $k;
                        break;
                    }
                }
                if ($digit > 0) {
                    [, $rem] = _bc_str_sub($rem, _bc_str_mul($den, (string) $digit));
                }
                $out .= (string) $digit;
            }
            $out = ltrim($out, '0');

            return $out === '' ? '0' : $out;
        }
    }

    if (! function_exists('bcadd')) {
        /**
         * @return numeric-string
         */
        function bcadd(string $num1, string $num2, ?int $scale = null): string
        {
            $s = max(0, $scale ?? 0);
            [$s1, $i1, $f1] = _bc_parse($num1);
            [$s2, $i2, $f2] = _bc_parse($num2);
            $maxDec = max(strlen($f1), strlen($f2), $s);
            $f1 = str_pad($f1, $maxDec, '0');
            $f2 = str_pad($f2, $maxDec, '0');
            $d1 = $i1.$f1;
            $d2 = $i2.$f2;

            // Penjumlahan string murni — aman untuk nilai > PHP_INT_MAX.
            if ($s1 === $s2) {
                $sign = $s1;
                $digits = _bc_str_add($d1, $d2);
            } elseif (_bc_str_cmp($d1, $d2) >= 0) {
                $sign = $s1;
                [, $digits] = _bc_str_sub($d1, $d2);
            } else {
                $sign = $s2;
                [, $digits] = _bc_str_sub($d2, $d1);
            }

            return _bc_format($sign, $digits, $maxDec, $s);
        }
    }

    if (! function_exists('bcsub')) {
        /**
         * @return numeric-string
         */
        function bcsub(string $num1, string $num2, ?int $scale = null): string
        {
            $s = max(0, $scale ?? 0);
            [$s1, $i1, $f1] = _bc_parse($num1);
            [$s2, $i2, $f2] = _bc_parse($num2);
            $maxDec = max(strlen($f1), strlen($f2), $s);
            $f1 = str_pad($f1, $maxDec, '0');
            $f2 = str_pad($f2, $maxDec, '0');
            $d1 = $i1.$f1;
            $d2 = $i2.$f2;

            // $d1 - $d2 dengan tanda; gunakan besaran absolut dan bandingkan.
            // $num1 = $s1*$d1, $num2 = $s2*$d2  =>  hasil = $s1*$d1 - $s2*$d2
            if ($s1 === $s2) {
                [$sign, $digits] = _bc_str_sub($d1, $d2);
                $sign *= $s1;
            } else {
                $sign = $s1;
                $digits = _bc_str_add($d1, $d2);
            }

            return _bc_format($sign, $digits, $maxDec, $s);
        }
    }

    if (! function_exists('bcmul')) {
        /**
         * @return numeric-string
         */
        function bcmul(string $num1, string $num2, ?int $scale = null): string
        {
            $s = max(0, $scale ?? 0);
            [$s1, $i1, $f1] = _bc_parse($num1);
            [$s2, $i2, $f2] = _bc_parse($num2);
            $d1 = $i1.$f1;
            $d2 = $i2.$f2;
            $dec = strlen($f1) + strlen($f2);
            $sign = ($s1 * $s2 === -1) ? -1 : 1;

            if (strlen($d1) < 9 && strlen($d2) < 9) {
                $prod = (int) $d1 * (int) $d2;

                return _bc_format($sign, (string) abs($prod), $dec, $s);
            }

            $prodStr = _bc_str_mul($d1, $d2);

            return _bc_format($sign, $prodStr, $dec, $s);
        }
    }

    if (! function_exists('bcdiv')) {
        /**
         * @return numeric-string
         */
        function bcdiv(string $num1, string $num2, ?int $scale = null): string
        {
            $s = max(0, $scale ?? 0);
            [$s1, $i1, $f1] = _bc_parse($num1);
            [$s2, $i2, $f2] = _bc_parse($num2);
            $d1 = $i1.$f1;
            $d2 = $i2.$f2;
            if (trim(str_replace('0', '', $d2)) === '') {
                throw new DivisionByZeroError('Division by zero');
            }

            $dec1 = strlen($f1);
            $dec2 = strlen($f2);
            // bcmath asli memotong (truncate) hasil pembagian pada $scale digit.
            $shift = $s + $dec2 - $dec1;
            if ($shift >= 0) {
                $num = $d1.str_repeat('0', $shift);
                $denom = $d2;
            } else {
                $num = $d1;
                $denom = $d2.str_repeat('0', -$shift);
            }
            $q = _bc_str_div($num, $denom);
            $sign = ($s1 * $s2 === -1) ? -1 : 1;

            return _bc_format($sign, $q, $s, $s);
        }
    }

    if (! function_exists('bccomp')) {
        function bccomp(string $num1, string $num2, ?int $scale = null): int
        {
            $s = max(0, $scale ?? 0);
            $diff = bcsub(bc_num($num1), bc_num($num2), $s);
            if ($diff === '0' || preg_match('/^0(?:\.0*)?$/', $diff)) {
                return 0;
            }

            return str_starts_with($diff, '-') ? -1 : 1;
        }
    }

    if (! function_exists('bcpow')) {
        function bcpow(string $num, string $exponent, ?int $scale = null): string
        {
            $base = (float) $num;
            $exp = (int) $exponent;
            $res = $base ** $exp;

            return $scale !== null ? sprintf('%.'.$scale.'f', $res) : (string) (int) $res;
        }
    }
}
