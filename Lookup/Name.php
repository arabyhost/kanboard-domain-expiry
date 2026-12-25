<?php

namespace Kanboard\Plugin\DomainExpiry\Lookup;

/**
 * The domain names in a text, in the form registries know: lower case, and "xn--…" for letters outside a to z.
 */
class Name
{
    /** @return string[] "Renew https://Example.com/shop" gives "example.com" */
    public static function all($text)
    {
        $label = '[\p{L}\p{N}](?:[\p{L}\p{M}\p{N}\x{200C}-]{0,61}[\p{L}\p{M}\p{N}])?';
        // Not the name in an email address, and not "page.html" in "example.com/page.html".
        preg_match_all("/(?<![\p{L}\p{M}\p{N}@.\/_-])(?:https?:\/\/)?((?:$label\.)+$label)(?![\p{L}\p{M}\p{N}@_-])/iu", (string) $text, $found);
        $names = [];

        foreach ($found[1] ?? [] as $name) {
            $name = self::ascii($name);

            if ($name !== null && ! in_array($name, $names, true)) {
                $names[] = $name;
            }
        }

        return $names;
    }

    private static function ascii($name)
    {
        $labels = explode('.', mb_strtolower(\Normalizer::normalize($name, \Normalizer::FORM_C) ?: $name, 'UTF-8'));

        foreach ($labels as $i => $label) {
            if (preg_match('/[^a-z0-9-]/', $label)) {
                $labels[$i] = 'xn--'.self::punycode($label);
            }

            if (strlen($labels[$i]) > 63) {
                return null;
            }
        }

        // The last part has a letter in it, unlike "1.2.60" and "192.0.2.1".
        return preg_match('/^(?:[a-z]{2,63}|xn--[a-z0-9-]{2,59})$/', end($labels)) && strlen(implode('.', $labels)) <= 253
            ? implode('.', $labels)
            : null;
    }

    /** RFC 3492, section 6.3. PHP's own function needs the intl extension, which Kanboard's image does not have. */
    private static function punycode($label)
    {
        $points = array_map(function ($letter) { return mb_ord($letter, 'UTF-8'); }, preg_split('//u', $label, -1, PREG_SPLIT_NO_EMPTY));
        $plain = array_filter($points, function ($point) { return $point < 128; });
        $out = implode('', array_map('chr', $plain));
        $done = $basic = count($plain);
        $out .= $basic > 0 ? '-' : '';
        $n = 128;
        $delta = 0;
        $bias = 72;

        while ($done < count($points)) {
            $next = min(array_filter($points, function ($point) use ($n) { return $point >= $n; }));
            $delta += ($next - $n) * ($done + 1);
            $n = $next;

            foreach ($points as $point) {
                if ($point < $n) {
                    $delta++;
                } elseif ($point === $n) {
                    for ($q = $delta, $k = 36; ; $k += 36) {
                        $t = max(1, min(26, $k - $bias));

                        if ($q < $t) {
                            break;
                        }

                        $out .= self::digit($t + ($q - $t) % (36 - $t));
                        $q = intdiv($q - $t, 36 - $t);
                    }

                    $out .= self::digit($q);
                    $delta = $done === $basic ? intdiv($delta, 700) : intdiv($delta, 2);
                    $delta += intdiv($delta, $done + 1);

                    for ($k = 0; $delta > 455; $k += 36) {
                        $delta = intdiv($delta, 35);
                    }

                    $bias = $k + intdiv(36 * $delta, $delta + 38);
                    $delta = 0;
                    $done++;
                }
            }

            $delta++;
            $n++;
        }

        return $out;
    }

    private static function digit($value)
    {
        return chr($value < 26 ? $value + 97 : $value + 22);
    }
}
