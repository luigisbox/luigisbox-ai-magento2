<?php
declare(strict_types=1);

namespace LuigisboxAi\Integration\Model;

/**
 * The text of HTML content as the catalog holds it: without markup, without the contents of style
 * and script elements (Page Builder keeps its CSS inline), and without Magento directives such as
 * {{widget …}}, which render to markup, not text.
 */
class PlainText
{
    public function of(string $html): string
    {
        $text = preg_replace('/<(style|script)\b[^>]*>.*?<\/\1\s*>/is', ' ', $html);
        $text = preg_replace('/\{\{.*?\}\}/s', ' ', $text);
        $text = strip_tags(preg_replace('/<(br|\/p|\/div|\/li|\/h\d)\b[^>]*>/i', ' $0', $text));
        // Decodes entities into the text sent to the catalog; nothing here is output as HTML.
        // phpcs:ignore Magento2.Functions.DiscouragedFunction -- decodes text that is never output as HTML
        $text = html_entity_decode($text);

        return trim(preg_replace('/\s+/u', ' ', $text));
    }
}
