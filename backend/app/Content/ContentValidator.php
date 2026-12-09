<?php

namespace App\Content;

use App\Support\ApiException;
use App\Support\Slug;

/**
 * Shape and safety checks for each content document, ported from the Next.js admin routes.
 * Every link must be a site path or https; every image must come from the media library, /images/ or https.
 */
final class ContentValidator
{
    private const POSITION = '/^(left|center|right|[0-9]{1,3}%)(\s+(top|center|bottom|[0-9]{1,3}%))?$/';

    public const INSTITUTIONAL_KEYS = ['about', 'heritage', 'story', 'legacy', 'orchestra', 'members', 'music', 'ministry'];

    // ---- helpers -------------------------------------------------------------------------------

    private static function str(mixed $value, int $max, bool $required = false): bool
    {
        return is_string($value) && mb_strlen($value) <= $max && (! $required || trim($value) !== '');
    }

    private static function optStr(array $data, string $key, int $max): bool
    {
        return ! array_key_exists($key, $data) || $data[$key] === null || self::str($data[$key], $max);
    }

    /** Empty, a same-site path, or an https URL. */
    public static function safeUrl(mixed $value): bool
    {
        if ($value === null || $value === '') {
            return true;
        }
        if (! is_string($value) || strlen($value) > 2048 || preg_match('/[\x00-\x20\x7F]/', $value)) {
            return false;
        }
        if (str_starts_with($value, '/')) {
            return ! str_starts_with($value, '//') && ! str_starts_with($value, '/\\');
        }
        $parts = parse_url($value);

        return is_array($parts) && strtolower($parts['scheme'] ?? '') === 'https' && ! empty($parts['host'])
            && ! isset($parts['user']) && ! isset($parts['pass']);
    }

    private static function safeImage(mixed $value): bool
    {
        return is_string($value) && (str_starts_with($value, '/images/') || str_starts_with($value, '/api/media/') || preg_match('#^https://#i', $value))
            && self::safeUrl($value);
    }

    private static function list(mixed $value, int $max): bool
    {
        return is_array($value) && array_is_list($value) && count($value) <= $max;
    }

    private static function obj(mixed $value): bool
    {
        return is_array($value) && ($value === [] || ! array_is_list($value));
    }

    private static function date(mixed $value): bool
    {
        return is_string($value) && $value !== '' && strtotime($value) !== false;
    }

    private static function fail(string $message, int $status = 400): never
    {
        throw new ApiException($message, $status);
    }

    private static function size(array $data, int $max = 500_000): void
    {
        if (strlen(json_encode($data)) > $max) {
            self::fail('The content exceeds the allowed size.', 413);
        }
    }

    // ---- history -------------------------------------------------------------------------------

    public static function history(array $c): array
    {
        if (($c['version'] ?? null) !== 1 || ! is_array($c['milestones'] ?? null) || ! is_array($c['founders'] ?? null)
            || ! is_array($c['media'] ?? null) || ! is_array($c['videos'] ?? null)
            || (array_key_exists('galleryEntries', $c) && ! is_array($c['galleryEntries']))) {
            self::fail('The submitted history content is not valid.');
        }
        $gallery = $c['galleryEntries'] ?? [];
        $invalidGallery = false;
        foreach ($gallery as $entry) {
            $ok = is_array($entry) && self::str($entry['id'] ?? null, 100, true) && self::str($entry['title'] ?? null, 240)
                && is_string($entry['date'] ?? null) && self::optStr($entry, 'subtitle', 500)
                && is_numeric($entry['sortOrder'] ?? null) && is_bool($entry['published'] ?? null)
                && self::list($entry['subEntries'] ?? null, 100);
            if ($ok) {
                foreach ($entry['subEntries'] as $sub) {
                    $ok = $ok && is_array($sub) && self::str($sub['id'] ?? null, 100, true) && self::str($sub['title'] ?? null, 240)
                        && self::optStr($sub, 'subtitle', 500) && is_numeric($sub['sortOrder'] ?? null);
                }
            }
            $invalidGallery = $invalidGallery || ! $ok;
        }
        if (count($c['milestones']) > 250 || count($c['founders']) > 250 || count($c['media']) > 500
            || count($c['videos']) > 250 || count($gallery) > 250 || $invalidGallery) {
            self::fail('The content exceeds the allowed item limits or contains an invalid Gallery collection.', 413);
        }
        foreach ($c['milestones'] as $m) {
            if (! is_array($m) || ! self::str($m['id'] ?? null, 100, true) || ! self::str($m['year'] ?? null, 20) || ! self::str($m['title'] ?? null, 240)
                || ! self::str($m['kind'] ?? null, 120) || ! self::str($m['text'] ?? null, 8000) || ! is_bool($m['published'] ?? null)
                || ! self::optStr($m, 'editorialNote', 4000)) {
                self::fail('Each milestone needs a year, title, type, text and publication setting.');
            }
        }
        foreach ($c['founders'] as $f) {
            if (! is_array($f) || ! self::str($f['id'] ?? null, 100, true) || ! self::str($f['name'] ?? null, 240, true)
                || ! self::str($f['instrument'] ?? null, 180) || ! self::str($f['section'] ?? null, 180) || ! self::str($f['biography'] ?? null, 20000)
                || ! self::safeUrl($f['profileLink'] ?? '') || ! is_bool($f['published'] ?? null)) {
                self::fail('Each founding member needs a name, valid profile link and publication setting.');
            }
        }
        foreach ($c['media'] as $item) {
            if (! is_array($item) || ! self::str($item['id'] ?? null, 100, true) || MediaUsage::pathFrom($item['pathname'] ?? null, true) === null
                || ! self::str($item['alt'] ?? null, 1000) || ! self::str($item['caption'] ?? null, 2000) || ! self::str($item['credit'] ?? null, 500)
                || ! self::str($item['page'] ?? null, 60) || ! self::str($item['collection'] ?? null, 180) || ! is_bool($item['published'] ?? null)) {
                self::fail('Each history image must come from the media library and include its descriptive fields.');
            }
        }
        foreach ($c['videos'] as $video) {
            if (! is_array($video) || ! self::str($video['id'] ?? null, 100, true) || ! self::str($video['title'] ?? null, 240)
                || ! self::str($video['description'] ?? null, 4000) || ! is_string($video['youtubeUrl'] ?? null)
                || ($video['youtubeUrl'] !== '' && ! preg_match('#^https://(www\.|m\.)?(youtube\.com|youtu\.be|youtube-nocookie\.com)/#i', $video['youtubeUrl']))
                || ! is_bool($video['published'] ?? null)) {
                self::fail('Each video needs a title and a secure YouTube address.');
            }
        }
        self::size($c, 2_000_000);

        $c['galleryEntries'] = array_values($gallery);
        $c['version'] = 1;
        $c['updatedAt'] = now()->toIso8601ZuluString('millisecond');

        return $c;
    }

    // ---- homepage ------------------------------------------------------------------------------

    public static function homepage(mixed $c): array
    {
        if (! self::obj($c) || ($c['version'] ?? null) !== 1 || ! is_array($c['sections'] ?? null) || ! is_array($c['links'] ?? null)
            || ! is_array($c['hero'] ?? null) || ! is_array($c['feature'] ?? null) || ! is_array($c['theme'] ?? null) || ! is_array($c['news'] ?? null)
            || ! is_array($c['history'] ?? null) || ! is_array($c['event'] ?? null) || ! is_array($c['media'] ?? null) || ! is_array($c['media']['items'] ?? null)) {
            self::fail('The submitted homepage content is not valid.');
        }
        foreach (['purple', 'plum', 'magenta', 'gold'] as $key) {
            if (! is_string($c['theme'][$key] ?? null) || ! preg_match('/^#[0-9a-f]{6}$/i', $c['theme'][$key])) {
                self::fail('All four site colours must be valid six-digit hex values.');
            }
        }
        $hrefs = [$c['hero']['href'] ?? null, $c['history']['href'] ?? null, $c['feature']['href'] ?? null, $c['event']['href'] ?? null, $c['news']['href'] ?? null];
        foreach ($c['links'] as $link) {
            $hrefs[] = is_array($link) ? ($link['href'] ?? null) : null;
        }
        foreach ($c['media']['items'] as $item) {
            $hrefs[] = is_array($item) ? ($item['href'] ?? null) : null;
        }
        foreach ($hrefs as $href) {
            if (! is_string($href) || ! self::safeUrl($href)) {
                self::fail('Homepage links must use a site path or a secure HTTPS address.');
            }
        }
        if (! empty($c['hero']['secondaryHref']) && ! self::safeUrl($c['hero']['secondaryHref'])) {
            self::fail('Homepage links must use a site path or a secure HTTPS address.');
        }
        $images = [$c['hero']['image']['src'] ?? null, $c['feature']['image']['src'] ?? null];
        foreach ($c['media']['items'] as $item) {
            $images[] = $item['image']['src'] ?? null;
        }
        foreach ($images as $src) {
            if (! self::safeImage($src)) {
                self::fail('Homepage images must use the shared media library, an approved site image or a secure HTTPS address.');
            }
        }
        if (count($c['links']) > 12 || count($c['sections']) > 12 || count($c['media']['items']) > 12) {
            self::fail('The homepage content exceeds the allowed limits.', 413);
        }
        self::size($c);

        return $c;
    }

    // ---- institutional pages -------------------------------------------------------------------

    private static function destination(mixed $value, bool $allowMediaOnly = false): bool
    {
        if ($value === null || $value === '') {
            return true;
        }
        if (! self::safeUrl($value)) {
            return false;
        }
        if ($allowMediaOnly && str_starts_with($value, '/')) {
            return str_starts_with($value, '/api/media/') || str_starts_with($value, '/images/');
        }

        return true;
    }

    public static function institutional(mixed $pages): array
    {
        if (! self::obj($pages)) {
            self::fail('The submitted content is not valid.');
        }
        foreach (self::INSTITUTIONAL_KEYS as $key) {
            $p = $pages[$key] ?? null;
            if (! is_array($p) || ($p['key'] ?? null) !== $key || ! self::str($p['title'] ?? null, 180) || ! self::str($p['intro'] ?? null, 5000)
                || ! self::list($p['sections'] ?? null, 30) || ! self::list($p['items'] ?? null, 100)) {
                self::fail('One or more page records are incomplete or exceed the allowed limits.');
            }
            foreach ($p['sections'] as $s) {
                if (! is_array($s) || ! self::str($s['heading'] ?? null, 180) || ! self::str($s['body'] ?? null, 8000)
                    || (array_key_exists('visible', $s) && ! is_bool($s['visible']))
                    || (array_key_exists('variant', $s) && ! in_array($s['variant'], ['plain', 'tinted', 'accent'], true))) {
                    self::fail('Each page section needs a valid heading, body and presentation style.');
                }
            }
            $position = fn ($v) => $v === null || (is_string($v) && preg_match(self::POSITION, $v));
            if (! self::destination($p['heroImage'] ?? null, true) || ! self::optStr($p, 'heroImageAlt', 1000)
                || ! $position($p['heroImagePosition'] ?? null)
                || (array_key_exists('heroOverlay', $p) && ! in_array($p['heroOverlay'], ['strong', 'balanced', 'light', 'none'], true))
                || (array_key_exists('heroHeight', $p) && ! in_array($p['heroHeight'], ['compact', 'standard', 'tall'], true))
                || (array_key_exists('heroAlignment', $p) && ! in_array($p['heroAlignment'], ['left', 'center'], true))
                || ! self::optStr($p, 'ctaLabel', 100) || ! self::destination($p['ctaHref'] ?? null)) {
                self::fail('Hero image, positioning, presentation and call-to-action settings are invalid.');
            }
            $slugs = [];
            foreach ($p['items'] as $item) {
                $slug = $item['slug'] ?? null;
                if (! is_array($item) || ! self::str($item['title'] ?? null, 180)
                    || ($slug !== null && (! is_string($slug) || strlen($slug) > 180 || ($slug !== '' && ! Slug::valid($slug))))
                    || ! self::optStr($item, 'id', 100) || ! self::str($item['description'] ?? null, 8000)
                    || (array_key_exists('visible', $item) && ! is_bool($item['visible']))
                    || ! $position($item['imagePosition'] ?? null)
                    || ! self::destination($item['link'] ?? null) || ! self::destination($item['mediaUrl'] ?? null)
                    || ! self::destination($item['image'] ?? null, true)) {
                    self::fail('Featured records need valid titles, descriptions, slugs and safe media/link destinations.');
                }
                if (is_string($slug) && $slug !== '') {
                    $slugs[] = $slug;
                }
            }
            if (count(array_unique($slugs)) !== count($slugs)) {
                self::fail('Each detail page needs a unique URL slug.', 409);
            }
        }
        self::size($pages, 1_000_000);

        return $pages;
    }

    // ---- patron profile ------------------------------------------------------------------------

    public static function patron(mixed $page): array
    {
        $ok = self::obj($page);
        foreach (['eyebrow', 'firstNameLine', 'surname', 'subtitle', 'heroIntro', 'openingEyebrow', 'openingHeading', 'openingText', 'closingEyebrow', 'closingText'] as $key) {
            $ok = $ok && self::str($page[$key] ?? null, 5000);
        }
        $ok = $ok && self::list($page['sections'] ?? null, 30);
        if ($ok) {
            foreach ($page['sections'] as $section) {
                $ok = $ok && is_array($section) && self::str($section['id'] ?? null, 100) && self::str($section['heading'] ?? null, 240)
                    && self::list($section['paragraphs'] ?? null, 20);
                foreach ($ok ? $section['paragraphs'] : [] as $paragraph) {
                    $ok = $ok && self::str($paragraph, 10000);
                }
            }
        }
        $portrait = $ok ? ($page['portrait'] ?? null) : null;
        $ok = $ok && is_array($portrait) && self::str($portrait['pathname'] ?? null, 500)
            && ($portrait['pathname'] === '' || MediaUsage::pathFrom($portrait['pathname'], true) !== null)
            && self::str($portrait['alt'] ?? null, 500) && self::str($portrait['caption'] ?? null, 1000)
            && self::str($portrait['credit'] ?? null, 500) && is_bool($portrait['published'] ?? null);
        if (! $ok) {
            self::fail('The biography content is incomplete or exceeds the allowed limits.');
        }

        return $page;
    }

    // ---- events, news, gallery, contact and site settings --------------------------------------

    public static function siteContent(mixed $data): array
    {
        if (! self::obj($data) || ! is_array($data['events'] ?? null) || ! is_array($data['news'] ?? null)) {
            self::fail('The content format is invalid. Check required fields, dates, unique slugs and secure links.');
        }
        $data = self::fillMissingSlugs($data);
        if (! self::validSiteContent($data)) {
            self::fail('The content format is invalid. Check required fields, dates, unique slugs and secure links.');
        }
        $data['version'] = 1;
        $data['updatedAt'] = now()->toIso8601ZuluString('millisecond');

        return $data;
    }

    private static function fillMissingSlugs(array $content): array
    {
        foreach (['events' => 'event', 'news' => 'story'] as $key => $fallback) {
            $existing = array_map(fn ($item) => is_array($item) ? ($item['slug'] ?? null) : null, $content[$key]);
            $used = [];
            foreach ($content[$key] as $index => $item) {
                if (! is_array($item)) {
                    continue;
                }
                $slug = is_string($item['slug'] ?? null) ? trim($item['slug']) : '';
                if ($slug === '') {
                    $slug = Slug::unique((string) ($item['title'] ?? ''), [...$existing, ...$used], $fallback);
                }
                $used[] = $slug;
                $content[$key][$index]['slug'] = $slug;
            }
        }

        return $content;
    }

    private static function validSiteContent(array $d): bool
    {
        $status = fn ($v) => in_array($v, ['draft', 'published', 'archived'], true);
        if (($d['version'] ?? null) !== 1 || ! self::list($d['events'], 300) || ! self::list($d['news'], 500)
            || ! self::list($d['albums'] ?? null, 200) || ! self::obj($d['contact'] ?? null)) {
            return false;
        }
        foreach (['events', 'news'] as $key) {
            $slugs = array_column(array_filter($d[$key], fn ($i) => is_array($i) && ($i['status'] ?? null) === 'published'), 'slug');
            if (count(array_unique($slugs)) !== count($slugs)) {
                return false;
            }
        }
        foreach ($d['events'] as $e) {
            $ok = is_array($e) && self::str($e['title'] ?? null, 180, true) && self::str($e['slug'] ?? null, 180)
                && ($e['slug'] === '' || Slug::valid($e['slug'])) && $status($e['status'] ?? null)
                && is_string($e['startAt'] ?? null) && ($e['startAt'] === '' || self::date($e['startAt']))
                && ($e['status'] !== 'published' || (Slug::valid($e['slug']) && self::date($e['startAt'])))
                && (empty($e['endAt']) || (self::date($e['endAt']) && ($e['startAt'] === '' || strtotime($e['endAt']) >= strtotime($e['startAt']))))
                && self::str($e['venue'] ?? null, 300) && self::optStr($e, 'address', 500)
                && self::str($e['description'] ?? null, 8000) && self::str($e['programme'] ?? null, 8000)
                && self::safeUrl($e['image'] ?? null) && self::str($e['imageAlt'] ?? null, 500)
                && self::safeUrl($e['registrationUrl'] ?? null) && is_bool($e['featured'] ?? null)
                && (! array_key_exists('dateStatus', $e) || in_array($e['dateStatus'], ['provisional', 'confirmed'], true));
            foreach (['category', 'timezone', 'admission', 'performers', 'conductor', 'archiveSummary', 'planningMonth', 'scheduleText'] as $field) {
                $ok = $ok && self::optStr($e, $field, 8000);
            }
            if (! $ok) {
                return false;
            }
        }
        foreach ($d['news'] as $n) {
            if (! (is_array($n) && self::str($n['title'] ?? null, 180, true) && self::str($n['slug'] ?? null, 180)
                && ($n['slug'] === '' || Slug::valid($n['slug'])) && $status($n['status'] ?? null)
                && is_string($n['publishedAt'] ?? null) && ($n['publishedAt'] === '' || self::date($n['publishedAt']))
                && self::str($n['summary'] ?? null, 1200) && self::str($n['body'] ?? null, 50000)
                && ($n['status'] !== 'published' || (Slug::valid($n['slug']) && self::date($n['publishedAt']) && trim($n['body']) !== ''))
                && self::safeUrl($n['image'] ?? null) && self::str($n['imageAlt'] ?? null, 500)
                && self::str($n['author'] ?? null, 180) && self::safeUrl($n['sourceUrl'] ?? null))) {
                return false;
            }
        }
        foreach ($d['albums'] as $a) {
            if (! (is_array($a) && self::str($a['title'] ?? null, 180, true) && $status($a['status'] ?? null)
                && self::str($a['description'] ?? null, 4000) && self::str($a['collection'] ?? null, 180)
                && ($a['status'] !== 'published' || trim($a['collection']) !== '')
                && self::safeUrl($a['coverImage'] ?? null) && self::str($a['coverAlt'] ?? null, 500)
                && is_int($a['sortOrder'] ?? null) && $a['sortOrder'] >= 0)) {
                return false;
            }
        }
        $contact = $d['contact'];
        foreach (['intro', 'generalEmail', 'telephone', 'address', 'enquiryNote'] as $field) {
            if (! self::str($contact[$field] ?? null, 4000)) {
                return false;
            }
        }
        if ($contact['generalEmail'] !== '' && ! filter_var($contact['generalEmail'], FILTER_VALIDATE_EMAIL)) {
            return false;
        }
        if (! self::list($contact['socialLinks'] ?? null, 12)) {
            return false;
        }
        foreach ($contact['socialLinks'] as $link) {
            if (! is_array($link) || ! self::str($link['label'] ?? null, 100, true) || ! is_string($link['url'] ?? null) || ! self::safeUrl($link['url'])) {
                return false;
            }
            $footerField = in_array(strtolower(trim($link['label'])), ['instagram', 'facebook', 'youtube', 'whatsapp contact', 'whatsapp channel'], true);
            if (! $footerField && $link['url'] === '') {
                return false;
            }
        }
        if (isset($d['siteSettings'])) {
            $s = $d['siteSettings'];
            if (! is_array($s) || ! self::str($s['brandName'] ?? null, 120) || ! self::str($s['tagline'] ?? null, 240)
                || ! self::str($s['logoPath'] ?? null, 500)
                || ! (str_starts_with($s['logoPath'], '/images/') || str_starts_with($s['logoPath'], '/api/media/')) || ! self::safeUrl($s['logoPath'])) {
                return false;
            }
            foreach (['historyMenuLabel', 'exploreMenuLabel', 'peopleMenuLabel', 'footerExploreTitle', 'footerContactTitle', 'footerCommunityTitle'] as $field) {
                if (! self::str($s[$field] ?? null, 100)) {
                    return false;
                }
            }
            foreach (['primaryLinks', 'historyLinks', 'peopleLinks', 'exploreLinks', 'footerExploreLinks', 'footerCommunityLinks'] as $field) {
                if (! self::list($s[$field] ?? null, 20)) {
                    return false;
                }
                foreach ($s[$field] as $link) {
                    if (! is_array($link) || ! self::str($link['label'] ?? null, 100, true) || ! is_string($link['href'] ?? null) || ! self::safeUrl($link['href'])) {
                        return false;
                    }
                }
            }
        }
        $card = fn ($c) => is_array($c) && self::str($c['number'] ?? null, 20) && self::str($c['title'] ?? null, 180, true) && self::str($c['description'] ?? null, 4000);
        if (isset($d['actionPages'])) {
            foreach (['support', 'join'] as $key) {
                $page = $d['actionPages'][$key] ?? null;
                if (! is_array($page) || ! self::safeUrl($page['ctaHref'] ?? null) || ! self::list($page['cards'] ?? null, 12)) {
                    return false;
                }
                foreach (['heroEyebrow', 'title', 'heroText', 'sectionEyebrow', 'sectionTitle', 'intro', 'note', 'ctaEyebrow', 'ctaTitle', 'ctaText', 'ctaButton'] as $field) {
                    if (! self::str($page[$field] ?? null, 8000)) {
                        return false;
                    }
                }
                foreach ($page['cards'] as $c) {
                    if (! $card($c)) {
                        return false;
                    }
                }
            }
        }
        if (isset($d['musicSchool'])) {
            $m = $d['musicSchool'];
            foreach (['heroEyebrow', 'heroTitle', 'heroEmphasis', 'heroText', 'heroButton', 'introEyebrow', 'introTitle', 'learningEyebrow', 'learningTitle', 'learningText', 'instrumentsEyebrow', 'instrumentsTitle', 'instrumentsText', 'instrumentsLinkLabel', 'teamEyebrow', 'teamTitle', 'teamText', 'applicationEyebrow', 'applicationTitle', 'applicationText', 'applicationButton', 'portalNote'] as $field) {
                if (! is_array($m) || ! self::str($m[$field] ?? null, 8000)) {
                    return false;
                }
            }
            if (! self::safeUrl($m['instrumentsLinkHref'] ?? null) || ! self::safeUrl($m['applicationHref'] ?? null)
                || ! self::list($m['introParagraphs'] ?? null, 8) || ! self::list($m['learningAreas'] ?? null, 12)) {
                return false;
            }
            foreach ($m['introParagraphs'] as $p) {
                if (! self::str($p, 8000)) {
                    return false;
                }
            }
            foreach ($m['learningAreas'] as $c) {
                if (! $card($c)) {
                    return false;
                }
            }
        }

        return strlen(json_encode($d)) <= 500_000;
    }
}
