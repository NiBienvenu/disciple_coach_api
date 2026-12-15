<?php

namespace App\Services\Certificates;

use GdImage;

/**
 * Draws the certificate as a high resolution image (GD + the app's fonts),
 * in the DiscipleCoach theme: navy, gold and sand.
 */
final class CertificateRenderer
{
    /** A4 landscape at about 250 dpi. */
    public const WIDTH = 2925;

    public const HEIGHT = 2067;

    private GdImage $img;

    private string $dir;

    /** @var array<string, int> */
    private array $c = [];

    public function __construct()
    {
        $this->dir = resource_path('certificates');
    }

    /**
     * @param  array{
     *   recipient: string,
     *   coach: ?string,
     *   date: string,
     *   code: string,
     *   national: ?string,
     *   digital: ?string,
     *   parts?: list<string>,
     *   levels?: list<string>,
     * }  $data
     * @return string JPEG bytes
     */
    public function render(array $data): string
    {
        if (! function_exists('imagettftext')) {
            throw new \RuntimeException('GD with FreeType is required to draw the certificate.');
        }
        $w = self::WIDTH;
        $h = self::HEIGHT;
        $this->img = imagecreatetruecolor($w, $h);
        imagealphablending($this->img, true);
        imageantialias($this->img, true);

        $this->c = [
            'paper' => $this->rgb(0xFB, 0xF6, 0xEC),
            'navy' => $this->rgb(0x0B, 0x19, 0x41),
            'indigo' => $this->rgb(0x2B, 0x3D, 0x66),
            'gold' => $this->rgb(0xF6, 0xB2, 0x21),
            'goldDark' => $this->rgb(0xC9, 0x8A, 0x0E),
            'sand' => $this->rgb(0xF3, 0xE1, 0xC8),
            'taupe' => $this->rgb(0xA8, 0x9E, 0x8D),
            'ink' => $this->rgb(0x3A, 0x3F, 0x52),
        ];

        imagefilledrectangle($this->img, 0, 0, $w, $h, $this->c['paper']);
        $this->drawFrame($w, $h);
        $this->drawCorners($w, $h);

        $cx = (int) ($w / 2);

        // Logo
        $this->placeImage($this->dir.'/logo.png', $cx, 160, 400, null, centerX: true);

        // Eyebrow + title
        $this->spaced('CERTIFICAT DE FIN DE PARCOURS', 'WorkSans-SemiBold', 34, $cx, 530, $this->c['goldDark'], 14);
        $this->centered("Certificat d'accomplissement", 'Fraunces-Bold', 104, $cx, 670, $this->c['navy']);

        // Small gold divider with a diamond
        imagesetthickness($this->img, 4);
        imageline($this->img, $cx - 260, 738, $cx - 30, 738, $this->c['gold']);
        imageline($this->img, $cx + 30, 738, $cx + 260, 738, $this->c['gold']);
        imagefilledpolygon($this->img, [$cx, 720, $cx + 16, 738, $cx, 756, $cx - 16, 738], $this->c['gold']);

        $this->centered('Ce certificat est fièrement décerné à', 'WorkSans-Regular', 40, $cx, 840, $this->c['ink']);

        // Recipient name, shrunk if very long
        $size = 128;
        while ($size > 70 && $this->textWidth($data['recipient'], 'Fraunces-Bold', $size) > $w - 900) {
            $size -= 4;
        }
        $this->centered($data['recipient'], 'Fraunces-Bold', $size, $cx, 990, $this->c['navy']);
        $nameW = min($w - 900, $this->textWidth($data['recipient'], 'Fraunces-Bold', $size) + 120);
        imagesetthickness($this->img, 5);
        imageline($this->img, (int) ($cx - $nameW / 2), 1040, (int) ($cx + $nameW / 2), 1040, $this->c['gold']);

        // Brief
        $coach = trim((string) $data['coach']);
        $parts = $data['parts'] ?? [];
        if ($parts === []) {
            $parts = ['Connecte ta vie à Jésus', 'Bâtis ton fondement en Christ', 'Faire des disciples'];
        }
        $levels = $data['levels'] ?? [];
        $brief = 'pour avoir terminé tout le parcours de formation de disciples DiscipleCoach';
        $brief .= $coach !== '' ? ', accompagné(e) par son coach '.$coach : '';
        $brief .= ' : '.self::joinFr(array_map(fn ($p) => '« '.$p.' »', $parts));
        if ($levels !== []) {
            $brief .= ' ('.self::joinFr($levels).')';
        }
        $brief .= '. Il/elle a appris à connaître Jésus, à bâtir sa foi sur Christ et à faire d\'autres disciples.';
        $this->paragraph($brief, 'WorkSans-Regular', 34, $cx, 1085, 2000, 56, $this->c['ink'], $coach);

        // Date and number, on one line under the text
        $dateText = 'Délivré le '.$data['date'];
        $dateW = $this->textWidth($dateText, 'Fraunces-Bold', 40);
        $badgeText = 'N° '.$data['code'];
        $badgeW = $this->textWidth($badgeText, 'WorkSans-SemiBold', 26) + 68;
        $rowX = (int) ($cx - ($dateW + 40 + $badgeW) / 2);
        $this->draw($dateText, 'Fraunces-Bold', 40, $rowX, 1470, $this->c['navy']);
        $this->badge((int) ($rowX + $dateW + 40 + $badgeW / 2), 1456, $badgeText);

        // Signatures: digital coordinator on the left, national director on
        // the right, one shared seal between them overlapping both lines.
        $sigY = 1700;
        $leftX = $cx - 560;
        $rightX = $cx + 560;
        $this->signature($leftX, $sigY, $data['digital'], 'Coordinateur de la Stratégie Digitale');
        $this->signature($rightX, $sigY, $data['national'], 'Directeur National');
        // Drawn last so it sits over the inner ends of both lines, like a real stamp.
        $this->placeImage($this->dir.'/stamp.png', $cx, $sigY - 200, 330, -8.0, centerX: true);

        $this->centered('Campus pour Christ au Burundi  ·  DiscipleCoach', 'WorkSans-Medium', 28, $cx, $h - 120, $this->c['taupe']);

        ob_start();
        imagejpeg($this->img, null, 82); // smaller file, still sharp
        $jpeg = (string) ob_get_clean();
        imagedestroy($this->img);

        return $jpeg;
    }

    /** "a, b et c" */
    private static function joinFr(array $items): string
    {
        $items = array_values($items);
        if (count($items) <= 1) {
            return $items[0] ?? '';
        }
        $last = array_pop($items);

        return implode(', ', $items).' et '.$last;
    }

    private function drawFrame(int $w, int $h): void
    {
        // Thick navy frame, then a thin gold line inside it
        imagesetthickness($this->img, 1);
        $t = 46;
        imagefilledrectangle($this->img, 0, 0, $w, $t, $this->c['navy']);
        imagefilledrectangle($this->img, 0, $h - $t, $w, $h, $this->c['navy']);
        imagefilledrectangle($this->img, 0, 0, $t, $h, $this->c['navy']);
        imagefilledrectangle($this->img, $w - $t, 0, $w, $h, $this->c['navy']);
        imagesetthickness($this->img, 4);
        imagerectangle($this->img, 78, 78, $w - 78, $h - 78, $this->c['gold']);
        imagesetthickness($this->img, 1);
        imagerectangle($this->img, 92, 92, $w - 92, $h - 92, $this->c['goldDark']);
    }

    private function drawCorners(int $w, int $h): void
    {
        // Modern geometric corners: navy triangle with a gold edge
        $s = 330;
        imagefilledpolygon($this->img, [0, 0, $s + 40, 0, 0, $s + 40], $this->c['gold']);
        imagefilledpolygon($this->img, [0, 0, $s, 0, 0, $s], $this->c['navy']);
        imagefilledpolygon($this->img, [$w, $h, $w - $s - 40, $h, $w, $h - $s - 40], $this->c['gold']);
        imagefilledpolygon($this->img, [$w, $h, $w - $s, $h, $w, $h - $s], $this->c['navy']);
    }

    private function signature(int $x, int $y, ?string $name, string $role): void
    {
        imagesetthickness($this->img, 3);
        imageline($this->img, $x - 330, $y, $x + 330, $y, $this->c['navy']);
        $name = trim((string) $name);
        if ($name !== '') {
            $this->centered($name, 'Fraunces-Bold', 40, $x, $y + 70, $this->c['navy']);
        }
        $this->centered($role, 'WorkSans-Medium', 30, $x, $y + 125, $this->c['indigo']);
    }

    private function badge(int $cx, int $y, string $text): void
    {
        $tw = $this->textWidth($text, 'WorkSans-SemiBold', 26);
        $x1 = (int) ($cx - $tw / 2 - 34);
        $x2 = (int) ($cx + $tw / 2 + 34);
        $r = 30;
        imagefilledrectangle($this->img, $x1 + $r, $y - $r, $x2 - $r, $y + $r, $this->c['navy']);
        imagefilledellipse($this->img, $x1 + $r, $y, $r * 2, $r * 2, $this->c['navy']);
        imagefilledellipse($this->img, $x2 - $r, $y, $r * 2, $r * 2, $this->c['navy']);
        $this->centered($text, 'WorkSans-SemiBold', 26, $cx, $y + 10, $this->c['gold']);
    }

    /**
     * Centered, word-wrapped paragraph. [$bold] (if found) is drawn in navy bold.
     */
    private function paragraph(string $text, string $font, int $size, int $cx, int $y, int $maxW, int $lineH, int $color, string $bold = ''): void
    {
        // Keep the bold phrase as one unbreakable token
        $token = "\u{E000}";
        if ($bold !== '') {
            $text = str_replace($bold, $token, $text);
        }
        $words = preg_split('/\s+/u', $text) ?: [];
        $boldFont = 'WorkSans-SemiBold';
        $measure = function (string $word) use ($font, $boldFont, $size, $token, $bold): int {
            if (str_contains($word, $token)) {
                $parts = explode($token, $word);

                return $this->textWidth($parts[0], $font, $size)
                    + $this->textWidth($bold, $boldFont, $size)
                    + $this->textWidth($parts[1] ?? '', $font, $size);
            }

            return $this->textWidth($word, $font, $size);
        };
        $space = $this->textWidth(' ', $font, $size) ?: (int) ($size * 0.3);

        $lines = [];
        $line = [];
        $lineW = 0;
        foreach ($words as $word) {
            $ww = $measure($word);
            if ($line !== [] && $lineW + $space + $ww > $maxW) {
                $lines[] = [$line, $lineW];
                $line = [];
                $lineW = 0;
            }
            $lineW += ($line === [] ? 0 : $space) + $ww;
            $line[] = [$word, $ww];
        }
        if ($line !== []) {
            $lines[] = [$line, $lineW];
        }

        foreach ($lines as $i => [$items, $width]) {
            $x = (int) ($cx - $width / 2);
            $by = $y + $i * $lineH + $size;
            foreach ($items as [$word, $ww]) {
                if (str_contains($word, $token)) {
                    $parts = explode($token, $word);
                    $x += $this->draw($parts[0], $font, $size, $x, $by, $color);
                    $x += $this->draw($bold, $boldFont, $size, $x, $by, $this->c['navy']);
                    $x += $this->draw($parts[1] ?? '', $font, $size, $x, $by, $color);
                } else {
                    $this->draw($word, $font, $size, $x, $by, $color);
                    $x += $ww;
                }
                $x += $space;
            }
        }
    }

    private function centered(string $text, string $font, int $size, int $cx, int $baseline, int $color): void
    {
        $this->draw($text, $font, $size, (int) ($cx - $this->textWidth($text, $font, $size) / 2), $baseline, $color);
    }

    /** Letter-spaced uppercase line, centered. */
    private function spaced(string $text, string $font, int $size, int $cx, int $baseline, int $color, int $gap): void
    {
        $chars = mb_str_split($text);
        $total = 0;
        foreach ($chars as $ch) {
            $total += $this->textWidth($ch, $font, $size) + $gap;
        }
        $x = (int) ($cx - ($total - $gap) / 2);
        foreach ($chars as $ch) {
            $x += $this->draw($ch, $font, $size, $x, $baseline, $color) + $gap;
        }
    }

    /** Draws text and returns its width. */
    private function draw(string $text, string $font, int $size, int $x, int $baseline, int $color): int
    {
        if ($text === '') {
            return 0;
        }
        imagettftext($this->img, $size, 0, $x, $baseline, $color, $this->font($font), $text);

        return $this->textWidth($text, $font, $size);
    }

    private function textWidth(string $text, string $font, int $size): int
    {
        if ($text === '') {
            return 0;
        }
        $box = imagettfbbox($size, 0, $this->font($font), $text);

        return $box === false ? 0 : (int) abs($box[2] - $box[0]);
    }

    private function font(string $name): string
    {
        return $this->dir.'/fonts/'.$name.'.ttf';
    }

    private function placeImage(string $path, int $x, int $top, int $width, ?float $angle, bool $centerX = false): void
    {
        $src = @imagecreatefrompng($path);
        if ($src === false) {
            return;
        }
        imagealphablending($src, true);
        imagesavealpha($src, true);
        $sw = imagesx($src);
        $sh = imagesy($src);
        $height = (int) round($sh * $width / $sw);
        $scaled = imagecreatetruecolor($width, $height);
        imagealphablending($scaled, false);
        imagesavealpha($scaled, true);
        imagefill($scaled, 0, 0, imagecolorallocatealpha($scaled, 0, 0, 0, 127));
        imagecopyresampled($scaled, $src, 0, 0, 0, 0, $width, $height, $sw, $sh);
        imagedestroy($src);

        if ($angle !== null) {
            $rotated = imagerotate($scaled, $angle, imagecolorallocatealpha($scaled, 0, 0, 0, 127));
            if ($rotated !== false) {
                imagedestroy($scaled);
                $scaled = $rotated;
                imagesavealpha($scaled, true);
            }
        }

        $dw = imagesx($scaled);
        $dh = imagesy($scaled);
        $dx = $centerX ? (int) ($x - $dw / 2) : $x;
        imagecopy($this->img, $scaled, $dx, $top, 0, 0, $dw, $dh);
        imagedestroy($scaled);
    }

    private function rgb(int $r, int $g, int $b): int
    {
        return (int) imagecolorallocate($this->img, $r, $g, $b);
    }
}
