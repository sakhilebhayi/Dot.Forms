<?php

namespace App\Support;

use BaconQrCode\Renderer\Image\SvgImageBackEnd;
use BaconQrCode\Renderer\ImageRenderer;
use BaconQrCode\Renderer\RendererStyle\RendererStyle;
use BaconQrCode\Writer;

/**
 * Pure text helpers the form builder uses: the custom-CSS sanitiser, the answer-key reader and the share QR code. Moved out of
 * the Livewire builder (EA-8, Q-02) so they can be tested without a component.
 */
final class FormBuilderText
{
    public static function customCss(string $css): string
    {
        // Resolve CSS escapes first (`@\69mport`, `u\72l(`), so the patterns below cannot be slipped past with them.
        $css = preg_replace_callback('/\\\\([0-9a-f]{1,6})\\s?/i', fn (array $m) => mb_chr((int) hexdec($m[1])) ?: '', $css) ?? '';
        $css = str_replace('\\', '', $css);

        $sanitized = preg_replace('/<[^>]*>/', '', $css) ?? '';
        $sanitized = preg_replace('/@import\s+[^;]+;?/i', '', $sanitized) ?? '';
        $sanitized = preg_replace('/expression\s*\([^)]*\)/i', '', $sanitized) ?? '';
        $sanitized = preg_replace('/javascript\s*:/i', '', $sanitized) ?? '';
        // EA-3 (S-25): no outside fetches -- a remote url() or @font-face would hand every
        // respondent's IP address to a third party. Only data: URLs survive.
        $sanitized = preg_replace('/url\s*\(\s*([\'"]?)\s*(?!data:)[^)]*\)/i', 'none', $sanitized) ?? '';
        // image-set() and src() fetch from a URL given as a bare string, which the url() rule above does not see.
        $sanitized = preg_replace('/(?:-webkit-)?image-set\\s*\\([^;}]*/i', 'none', $sanitized) ?? '';
        $sanitized = preg_replace('/\\bsrc\\s*\\([^)]*\\)/i', 'none', $sanitized) ?? '';
        $sanitized = preg_replace('/@font-face\s*\{[^}]*\}/i', '', $sanitized) ?? '';

        return trim($sanitized);
    }

    /**
     * @return array<mixed>
     */
    public static function answerKey(string $json): array
    {
        $trimmed = trim($json);

        if ($trimmed === '') {
            return [];
        }

        $decoded = json_decode($trimmed, true);

        return is_array($decoded) ? $decoded : [];
    }

    public static function qrSvg(string $url): string
    {
        $writer = new Writer(
            new ImageRenderer(
                new RendererStyle(168, 0),
                new SvgImageBackEnd
            )
        );

        return trim(preg_replace('/^<\?xml[^>]*\?>\s*/', '', $writer->writeString($url)) ?? '');
    }
}
