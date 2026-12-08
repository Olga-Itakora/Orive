<?php
/**
 * Generador de códigos QR (ISO/IEC 18004), sin dependencias ni servicios externos.
 * Modo byte (UTF-8), corrección de errores M (~15 %), versiones 1 a 40, con la máscara de menor penalización.
 * Basado en el algoritmo de referencia de Project Nayuki «QR Code generator» (licencia MIT).
 * Uso: qr_svg('https://…') devuelve un SVG con el margen de 4 módulos que pide la norma.
 */
declare(strict_types=1);

/** Codewords de corrección por bloque y número de bloques, nivel M, por versión (índice 0 sin uso). */
const QR_ECC_M = [-1, 10, 16, 26, 18, 24, 16, 18, 22, 22, 26, 30, 22, 22, 24, 24, 28, 28, 26, 26, 26, 26, 28, 28, 28, 28, 28, 28, 28, 28, 28, 28, 28, 28, 28, 28, 28, 28, 28, 28, 28];
const QR_BLOCKS_M = [-1, 1, 1, 1, 2, 2, 4, 4, 4, 5, 5, 5, 8, 9, 9, 10, 10, 11, 13, 14, 16, 17, 17, 18, 20, 21, 23, 25, 26, 28, 29, 31, 33, 35, 37, 38, 40, 43, 45, 47, 49];

/** Módulos disponibles para datos y corrección en una versión. */
function qr_raw_modules(int $ver): int
{
    $n = (16 * $ver + 128) * $ver + 64;
    if ($ver >= 2) {
        $a = intdiv($ver, 7) + 2;
        $n -= (25 * $a - 10) * $a - 55;
        if ($ver >= 7) $n -= 36;
    }
    return $n;
}

function qr_data_codewords(int $ver): int
{
    return intdiv(qr_raw_modules($ver), 8) - QR_ECC_M[$ver] * QR_BLOCKS_M[$ver];
}

/** Multiplicación en GF(2^8) con el polinomio 0x11D. */
function qr_gf_mul(int $x, int $y): int
{
    $z = 0;
    for ($i = 7; $i >= 0; $i--) {
        $z = (($z << 1) ^ (($z >> 7) * 0x11D)) & 0xFF;
        $z ^= (($y >> $i) & 1) * $x;
    }
    return $z;
}

function qr_rs_divisor(int $degree): array
{
    $res = array_fill(0, $degree, 0);
    $res[$degree - 1] = 1;
    $root = 1;
    for ($i = 0; $i < $degree; $i++) {
        for ($j = 0; $j < $degree; $j++) {
            $res[$j] = qr_gf_mul($res[$j], $root);
            if ($j + 1 < $degree) $res[$j] ^= $res[$j + 1];
        }
        $root = qr_gf_mul($root, 0x02);
    }
    return $res;
}

function qr_rs_remainder(array $data, array $divisor): array
{
    $res = array_fill(0, count($divisor), 0);
    foreach ($data as $b) {
        $factor = $b ^ array_shift($res);
        $res[] = 0;
        foreach ($divisor as $i => $d) $res[$i] ^= qr_gf_mul($d, $factor);
    }
    return $res;
}

/** Posiciones de los patrones de alineación. */
function qr_align_positions(int $ver): array
{
    if ($ver === 1) return [];
    $num = intdiv($ver, 7) + 2;
    $step = $ver === 32 ? 26 : (int) ceil(($ver * 4 + 4) / ($num * 2 - 2)) * 2;
    $res = [6];
    for ($pos = $ver * 4 + 10; count($res) < $num; $pos -= $step) array_splice($res, 1, 0, [$pos]);
    return $res;
}

/**
 * Matriz del código QR: array de filas de booleanos (true = módulo oscuro).
 * @throws InvalidArgumentException si el texto no cabe en un QR.
 */
function qr_matrix(string $text): array
{
    $bytes = array_values(unpack('C*', $text) ?: []);
    $len = count($bytes);
    for ($ver = 1; $ver <= 40; $ver++) {
        $bitsNeeded = 4 + ($ver <= 9 ? 8 : 16) + 8 * $len;
        if ($bitsNeeded <= qr_data_codewords($ver) * 8) break;
    }
    if ($ver > 40) throw new InvalidArgumentException('El texto es demasiado largo para un código QR.');
    $capacity = qr_data_codewords($ver) * 8;

    // Bits: modo byte, longitud, datos, terminador y relleno
    $bits = [];
    $push = function (int $val, int $n) use (&$bits): void { for ($i = $n - 1; $i >= 0; $i--) $bits[] = ($val >> $i) & 1; };
    $push(0x4, 4);
    $push($len, $ver <= 9 ? 8 : 16);
    foreach ($bytes as $b) $push($b, 8);
    $push(0, min(4, $capacity - count($bits)));
    $push(0, (8 - count($bits) % 8) % 8);
    for ($pad = 0xEC; count($bits) < $capacity; $pad ^= 0xEC ^ 0x11) $push($pad, 8);
    $data = [];
    foreach (array_chunk($bits, 8) as $byte) $data[] = (int) bindec(implode('', $byte));

    // Bloques con corrección Reed-Solomon, intercalados
    $numBlocks = QR_BLOCKS_M[$ver];
    $eccLen = QR_ECC_M[$ver];
    $rawCodewords = intdiv(qr_raw_modules($ver), 8);
    $numShort = $numBlocks - $rawCodewords % $numBlocks;
    $shortLen = intdiv($rawCodewords, $numBlocks);
    $divisor = qr_rs_divisor($eccLen);
    $blocks = [];
    for ($i = 0, $k = 0; $i < $numBlocks; $i++) {
        $n = $shortLen - $eccLen + ($i < $numShort ? 0 : 1);
        $dat = array_slice($data, $k, $n);
        $k += $n;
        $ecc = qr_rs_remainder($dat, $divisor);
        if ($i < $numShort) $dat[] = 0;
        $blocks[] = array_merge($dat, $ecc);
    }
    $codewords = [];
    for ($i = 0; $i < count($blocks[0]); $i++) {
        foreach ($blocks as $j => $blk) {
            if ($i !== $shortLen - $eccLen || $j >= $numShort) $codewords[] = $blk[$i];
        }
    }

    // Patrones fijos
    $size = $ver * 4 + 17;
    $m = array_fill(0, $size, array_fill(0, $size, false));
    $fn = array_fill(0, $size, array_fill(0, $size, false));
    $set = function (int $x, int $y, bool $dark) use (&$m, &$fn): void { $m[$y][$x] = $dark; $fn[$y][$x] = true; };
    for ($i = 0; $i < $size; $i++) { $set(6, $i, $i % 2 === 0); $set($i, 6, $i % 2 === 0); }
    foreach ([[3, 3], [$size - 4, 3], [3, $size - 4]] as [$cx, $cy]) {
        for ($dy = -4; $dy <= 4; $dy++) for ($dx = -4; $dx <= 4; $dx++) {
            $x = $cx + $dx; $y = $cy + $dy;
            if ($x >= 0 && $x < $size && $y >= 0 && $y < $size) { $d = max(abs($dx), abs($dy)); $set($x, $y, $d !== 2 && $d !== 4); }
        }
    }
    $al = qr_align_positions($ver);
    $na = count($al);
    for ($i = 0; $i < $na; $i++) for ($j = 0; $j < $na; $j++) {
        if (($i === 0 && $j === 0) || ($i === 0 && $j === $na - 1) || ($i === $na - 1 && $j === 0)) continue;
        for ($dy = -2; $dy <= 2; $dy++) for ($dx = -2; $dx <= 2; $dx++) $set($al[$i] + $dx, $al[$j] + $dy, max(abs($dx), abs($dy)) !== 1);
    }
    $drawFormat = function (int $mask) use ($set, $size): void {
        $data = (0 << 3) | $mask; // nivel M = 00
        $rem = $data;
        for ($i = 0; $i < 10; $i++) $rem = ($rem << 1) ^ (($rem >> 9) * 0x537);
        $b = (($data << 10) | $rem) ^ 0x5412;
        $bit = fn(int $i) => (($b >> $i) & 1) === 1;
        for ($i = 0; $i <= 5; $i++) $set(8, $i, $bit($i));
        $set(8, 7, $bit(6)); $set(8, 8, $bit(7)); $set(7, 8, $bit(8));
        for ($i = 9; $i < 15; $i++) $set(14 - $i, 8, $bit($i));
        for ($i = 0; $i < 8; $i++) $set($size - 1 - $i, 8, $bit($i));
        for ($i = 8; $i < 15; $i++) $set(8, $size - 15 + $i, $bit($i));
        $set(8, $size - 8, true);
    };
    $drawFormat(0);
    if ($ver >= 7) {
        $rem = $ver;
        for ($i = 0; $i < 12; $i++) $rem = ($rem << 1) ^ (($rem >> 11) * 0x1F25);
        $b = ($ver << 12) | $rem;
        for ($i = 0; $i < 18; $i++) {
            $bit = (($b >> $i) & 1) === 1;
            $a = $size - 11 + $i % 3; $c = intdiv($i, 3);
            $set($a, $c, $bit); $set($c, $a, $bit);
        }
    }

    // Datos en zigzag
    $i = 0;
    $total = count($codewords) * 8;
    for ($right = $size - 1; $right >= 1; $right -= 2) {
        if ($right === 6) $right = 5;
        for ($vert = 0; $vert < $size; $vert++) for ($j = 0; $j < 2; $j++) {
            $x = $right - $j;
            $y = (($right + 1) & 2) === 0 ? $size - 1 - $vert : $vert;
            if (!$fn[$y][$x] && $i < $total) { $m[$y][$x] = (($codewords[$i >> 3] >> (7 - ($i & 7))) & 1) === 1; $i++; }
        }
    }

    // Máscara con menor penalización
    $masked = function (array $m, int $mask) use ($fn, $size): array {
        for ($y = 0; $y < $size; $y++) for ($x = 0; $x < $size; $x++) {
            if ($fn[$y][$x]) continue;
            $inv = match ($mask) {
                0 => ($x + $y) % 2 === 0, 1 => $y % 2 === 0, 2 => $x % 3 === 0, 3 => ($x + $y) % 3 === 0,
                4 => (intdiv($x, 3) + intdiv($y, 2)) % 2 === 0, 5 => $x * $y % 2 + $x * $y % 3 === 0,
                6 => ($x * $y % 2 + $x * $y % 3) % 2 === 0, default => (($x + $y) % 2 + $x * $y % 3) % 2 === 0,
            };
            if ($inv) $m[$y][$x] = !$m[$y][$x];
        }
        return $m;
    };
    $best = null;
    $bestScore = PHP_INT_MAX;
    for ($mask = 0; $mask < 8; $mask++) {
        $drawFormat($mask);
        $cand = $masked($m, $mask); // los bits de formato de esta máscara ya están dibujados (son módulos fijos)
        $score = qr_penalty($cand);
        if ($score < $bestScore) { $bestScore = $score; $best = $cand; }
    }
    return $best;
}

/** Penalización de una máscara (reglas de la norma: rachas, bloques 2×2, patrones de localizador y equilibrio). */
function qr_penalty(array $m): int
{
    $size = count($m);
    $score = 0;
    $dark = 0;
    $finder = [[1, 0, 1, 1, 1, 0, 1, 0, 0, 0, 0], [0, 0, 0, 0, 1, 0, 1, 1, 1, 0, 1]];
    for ($pass = 0; $pass < 2; $pass++) {
        for ($a = 0; $a < $size; $a++) {
            $run = 1;
            $line = [];
            for ($b = 0; $b < $size; $b++) $line[] = $pass === 0 ? $m[$a][$b] : $m[$b][$a];
            for ($b = 1; $b < $size; $b++) {
                if ($line[$b] === $line[$b - 1]) { $run++; if ($run === 5) $score += 3; elseif ($run > 5) $score++; }
                else $run = 1;
            }
            $bitsLine = array_map('intval', $line);
            for ($b = 0; $b + 11 <= $size; $b++) {
                $seg = array_slice($bitsLine, $b, 11);
                if ($seg === $finder[0] || $seg === $finder[1]) $score += 40;
            }
        }
    }
    for ($y = 0; $y < $size; $y++) for ($x = 0; $x < $size; $x++) {
        if ($m[$y][$x]) $dark++;
        if ($x < $size - 1 && $y < $size - 1 && $m[$y][$x] === $m[$y][$x + 1] && $m[$y][$x] === $m[$y + 1][$x] && $m[$y][$x] === $m[$y + 1][$x + 1]) $score += 3;
    }
    $total = $size * $size;
    $k = (int) ceil(abs($dark * 20 - $total * 10) / $total) - 1;
    return $score + max(0, $k) * 10;
}

/** Código QR en SVG, con 4 módulos de margen blanco. $px: tamaño de cada módulo en el SVG. */
function qr_svg(string $text, int $px = 8): string
{
    $m = qr_matrix($text);
    $size = count($m);
    $border = 4;
    $dim = ($size + 2 * $border) * $px;
    $path = '';
    foreach ($m as $y => $row) {
        foreach ($row as $x => $dark) {
            if ($dark) $path .= 'M' . (($x + $border) * $px) . ' ' . (($y + $border) * $px) . 'h' . $px . 'v' . $px . 'h-' . $px . 'z';
        }
    }
    return '<svg xmlns="http://www.w3.org/2000/svg" viewBox="0 0 ' . $dim . ' ' . $dim . '" width="' . $dim . '" height="' . $dim . '" shape-rendering="crispEdges">'
        . '<rect width="' . $dim . '" height="' . $dim . '" fill="#ffffff"/><path d="' . $path . '" fill="#000000"/></svg>';
}
