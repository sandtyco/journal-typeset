<?php
/**
 * Helper normalisasi tabel & gambar IEEE untuk jurnal-typeset (PHP 7.4).
 * Lokasi: inc/ieee_table_helper.php
 */

if (!function_exists('jurnal_to_roman')) {
    function jurnal_to_roman(int $num): string
    {
        if ($num <= 0) {
            return 'I';
        }
        $map = [
            'M'  => 1000, 'CM' => 900, 'D'  => 500, 'CD' => 400,
            'C'  => 100,  'XC' => 90,  'L'  => 50,  'XL' => 40,
            'X'  => 10,   'IX' => 9,   'V'  => 5,   'IV' => 4,
            'I'  => 1,
        ];
        $out = '';
        foreach ($map as $glyph => $val) {
            while ($num >= $val) {
                $out .= $glyph;
                $num -= $val;
            }
        }
        return $out;
    }
}

if (!function_exists('jurnal_clean_caption_title')) {
    function jurnal_clean_caption_title(string $raw, string $prefixWord, string $fallback): string
    {
        $decoded = html_entity_decode($raw, ENT_QUOTES | ENT_HTML5, 'UTF-8');
        $text = trim(preg_replace('/\s+/u', ' ', $decoded));
        $pattern = '/^' . preg_quote($prefixWord, '/') . '\s*(?:[0-9]+|[ivxlcdm]+)[\s,:\.\-–—]*/iu';
        $clean = preg_replace($pattern, '', $text);
        $clean = trim((string)$clean, " ,\t\n\r\0\x0B");
        return $clean !== '' ? $clean : $fallback;
    }
}

if (!function_exists('jurnal_strip_ckeditor_table_styles')) {
    /**
     * Membersihkan inline style kaku bawaan CKEditor pada tabel/sel saat simpan draft.
     */
    function jurnal_strip_ckeditor_table_styles(string $html): string
    {
        if (trim($html) === '') {
            return $html;
        }

        $dom = new DOMDocument('1.0', 'UTF-8');
        $prev = libxml_use_internal_errors(true);

        $wrapped = '<div id="__editor_root__">' . $html . '</div>';
        $loaded = $dom->loadHTML(
            '<?xml encoding="utf-8" ?>' . $wrapped,
            LIBXML_HTML_NOIMPLIED | LIBXML_HTML_NODEFDTD
        );

        libxml_clear_errors();
        libxml_use_internal_errors($prev);

        if (!$loaded) {
            return $html;
        }

        $xpath = new DOMXPath($dom);

        foreach ($xpath->query('//figure[contains(concat(" ", normalize-space(@class), " "), " table ") or ./table]') as $fig) {
            if ($fig->hasAttribute('style')) {
                $fig->removeAttribute('style');
            }
        }
        foreach ($xpath->query('//table') as $tbl) {
            if ($tbl->hasAttribute('style')) {
                $tbl->removeAttribute('style');
            }
        }

        foreach ($xpath->query('//table//th|//table//td') as $cell) {
            if ($cell->hasAttribute('style')) {
                $cell->removeAttribute('style');
            }
            foreach ($xpath->query('.//span[@style]', $cell) as $span) {
                $style = strtolower($span->getAttribute('style'));
                if (strpos($style, 'font-size') !== false || strpos($style, 'color') !== false) {
                    while ($span->firstChild) {
                        $span->parentNode->insertBefore($span->firstChild, $span);
                    }
                    $span->parentNode->removeChild($span);
                }
            }
        }

        $root = $dom->getElementById('__editor_root__');
        if (!$root) {
            return $html;
        }

        $out = '';
        foreach ($root->childNodes as $child) {
            $out .= $dom->saveHTML($child);
        }

        $out = preg_replace('/(&nbsp;\s*){2,}/i', ' ', $out);
        return $out;
    }
}

if (!function_exists('normalize_ieee_tables_with_offset')) {
    /**
     * Memindahkan <figcaption> tabel ke atas <table> dengan format:
     * <strong>Table 1</strong>, Judul tabel (nomor berurutan lintas bagian).
     */
    function normalize_ieee_tables_with_offset(string $html, int &$offset): string
    {
        if (trim($html) === '') {
            return $html;
        }

        $dom = new DOMDocument('1.0', 'UTF-8');
        $prev = libxml_use_internal_errors(true);

        $wrapped = '<div id="__ieee_tbl_root__">' . $html . '</div>';
        $loaded = $dom->loadHTML(
            '<?xml encoding="utf-8" ?>' . $wrapped,
            LIBXML_HTML_NOIMPLIED | LIBXML_HTML_NODEFDTD
        );

        libxml_clear_errors();
        libxml_use_internal_errors($prev);

        if (!$loaded) {
            return $html;
        }

        $xpath = new DOMXPath($dom);
        $figures = $xpath->query('//figure[contains(concat(" ", normalize-space(@class), " "), " table ") or ./table]');

        foreach ($figures as $figure) {
            $table = $xpath->query('.//table', $figure)->item(0);
            if (!$table) {
                continue;
            }

            $offset++;
            $num = $offset;

            if ($figure->hasAttribute('style')) {
                $figure->removeAttribute('style');
            }
            if ($table->hasAttribute('style')) {
                $table->removeAttribute('style');
            }

            foreach ($xpath->query('.//th|.//td', $table) as $cell) {
                if ($cell->hasAttribute('style')) {
                    $cell->removeAttribute('style');
                }
                foreach ($xpath->query('.//span[@style]', $cell) as $span) {
                    $style = strtolower($span->getAttribute('style'));
                    if (strpos($style, 'font-size') !== false) {
                        while ($span->firstChild) {
                            $span->parentNode->insertBefore($span->firstChild, $span);
                        }
                        $span->parentNode->removeChild($span);
                    }
                }
            }

            $figcaption = $xpath->query('./figcaption', $figure)->item(0);
            $rawTitle = $figcaption ? $figcaption->textContent : 'Tabel pendukung';
            if ($figcaption) {
                $figcaption->parentNode->removeChild($figcaption);
            } else {
                $figcaption = $dom->createElement('figcaption');
            }

            $title = jurnal_clean_caption_title($rawTitle, 'Table', 'Tabel pendukung');

            while ($figcaption->firstChild) {
                $figcaption->removeChild($figcaption->firstChild);
            }

            $labelEl = $dom->createElement('strong', 'Table ' . $num);
            $labelEl->setAttribute('class', 'media-caption-label');

            $titleEl = $dom->createElement('span', ', ' . $title);
            $titleEl->setAttribute('class', 'media-caption-title');

            $figcaption->appendChild($labelEl);
            $figcaption->appendChild($titleEl);
            $figcaption->setAttribute('class', 'ieee-table-caption media-caption');

            $figure->insertBefore($figcaption, $table);
        }

        $root = $dom->getElementById('__ieee_tbl_root__');
        if (!$root) {
            return $html;
        }

        $out = '';
        foreach ($root->childNodes as $child) {
            $out .= $dom->saveHTML($child);
        }
        return $out;
    }
}

if (!function_exists('normalize_ieee_figures_with_offset')) {
    /**
     * Menyeragamkan <figcaption> gambar di bawah <img> dengan format:
     * <strong>Figure 1</strong>, Judul gambar (nomor berurutan lintas bagian).
     */
    function normalize_ieee_figures_with_offset(string $html, int &$offset): string
    {
        if (trim($html) === '') {
            return $html;
        }

        $dom = new DOMDocument('1.0', 'UTF-8');
        $prev = libxml_use_internal_errors(true);

        $wrapped = '<div id="__ieee_fig_root__">' . $html . '</div>';
        $loaded = $dom->loadHTML(
            '<?xml encoding="utf-8" ?>' . $wrapped,
            LIBXML_HTML_NOIMPLIED | LIBXML_HTML_NODEFDTD
        );

        libxml_clear_errors();
        libxml_use_internal_errors($prev);

        if (!$loaded) {
            return $html;
        }

        $xpath = new DOMXPath($dom);
        $figures = $xpath->query('//figure[not(contains(concat(" ", normalize-space(@class), " "), " table ")) and .//img]');

        foreach ($figures as $figure) {
            $img = $xpath->query('.//img', $figure)->item(0);
            if (!$img) {
                continue;
            }

            $offset++;
            $num = $offset;

            $figcaption = $xpath->query('./figcaption', $figure)->item(0);
            $rawTitle = $figcaption ? $figcaption->textContent : 'Gambar pendukung';
            if ($figcaption) {
                $figcaption->parentNode->removeChild($figcaption);
            } else {
                $figcaption = $dom->createElement('figcaption');
            }

            $title = jurnal_clean_caption_title($rawTitle, 'Figure', 'Gambar pendukung');

            while ($figcaption->firstChild) {
                $figcaption->removeChild($figcaption->firstChild);
            }

            $labelEl = $dom->createElement('strong', 'Figure ' . $num);
            $labelEl->setAttribute('class', 'media-caption-label');

            $titleEl = $dom->createElement('span', ', ' . $title);
            $titleEl->setAttribute('class', 'media-caption-title');

            $figcaption->appendChild($labelEl);
            $figcaption->appendChild($titleEl);
            $figcaption->setAttribute('class', 'ieee-figure-caption media-caption');

            $figure->appendChild($figcaption);
        }

        $root = $dom->getElementById('__ieee_fig_root__');
        if (!$root) {
            return $html;
        }

        $out = '';
        foreach ($root->childNodes as $child) {
            $out .= $dom->saveHTML($child);
        }
        return $out;
    }
}

if (!function_exists('normalize_ieee_tables')) {
    function normalize_ieee_tables(string $html): string
    {
        $offset = 0;
        return normalize_ieee_tables_with_offset($html, $offset);
    }
}