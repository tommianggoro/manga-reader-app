<?php
require_once __DIR__ . "/MangaSourceInterface.php";

/**
 * Adapter AsuraScans (asurascans.com). Data manga/chapter diambil lewat API JSON
 * milik frontend mereka (api.asurascans.com/api) -- scraping HTML sudah TIDAK
 * dipakai lagi utk manga/chapter karena halaman publik kini me-redirect ke URL
 * bersuffix build acak (`/comics/{slug}-a2cee785`) dan menolak request tanpa
 * header browser wajar. API-nya jauh lebih stabil: field terstruktur, satu
 * request chapter berisi pages + prev/next sekaligus.
 * `getTrending()` masih parsing HTML beranda (belum ada padanan API yg jelas).
 *
 * Kunci penting AsuraScans dibanding sumber lain:
 *  - `source_ref` = SLUG BERSIH manga (tanpa suffix build). `detect()` membuang
 *    suffix itu otomatis kalau user menempel URL publik.
 *  - PENTING soal `chapter_ref` (dipakai sbg `source_chapter_ref`): sync_functions.php
 *    men-dedup/resume cache (`chapter_sync_cursor`) HANYA berdasarkan (source,
 *    source_chapter_ref) -- TANPA manga_id. Kalau chapter_ref cuma angka polos
 *    ("8"), DUA manga AsuraScans berbeda yang sama2 py "chapter 8" akan TABRAKAN
 *    di kunci yang sama (chapter kedua gagal disimpan / kena skip keliru).
 *    Karena itu chapter_ref di sini SELALU berformat "{slug}/{nomor}", supaya unik
 *    global per sumber, bukan cuma nomor mentah.
 *  - Navigasi "jalan mundur" (prev_source_chapter_ref) diambil dari field
 *    `data.prev_chapter.number` di response API chapter (null di chapter pertama
 *    -> penanda alami chain selesai), bukan ditebak dari markup.
 *  - Gambar chapter ada di `data.chapter.pages[].url` (domain
 *    cdn.asurascans.com/asura-images/chapters/...).
 *
 * CATATAN: API ini bukan API publik bergaransi -- dipakai apa adanya oleh
 * frontend mereka, jadi bentuk respons bisa berubah kapan saja. Field yang
 * dipakai diberi fallback supaya tidak langsung meledak kalau sedikit berubah.
 */
class AsuraScansSource implements MangaSourceInterface
{
    private const BASE = "https://asurascans.com";
    // API JSON resmi yang dipakai frontend Asura (lebih stabil drpd scraping HTML;
    // halaman /comics/{slug} sekarang me-redirect ke URL bersuffix build acak).
    private const API_BASE = "https://api.asurascans.com/api";

    public function getKey(): string { return "asura"; }
    public function getLabel(): string { return "AsuraScans"; }
    public function getRateLimitDelayMs(): int { return 500; } // tetap sopan, walau API JSON stabil

    public function detect(string $input): ?string
    {
        $input = trim($input);
        // Terima URL manga detail ATAU URL chapter, ambil slug-nya saja:
        // https://asurascans.com/comics/{slug}/  atau  .../comics/{slug}/chapter/{n}
        if (preg_match('#^https?://(?:www\.)?asurascans\.com/comics/([a-z0-9\-]+)(?:/.*)?$#i', $input, $m)) {
            $slug = $this->stripBuildSuffix($m[1]);
            return $slug !== "" ? $slug : null;
        }
        return null;
    }

    /**
     * URL/slug publik Asura menyertakan hash build di akhir, mis.
     * "solo-swordmaster-a2cee785". API hanya mengenal slug bersihnya.
     */
    private function stripBuildSuffix(string $slug): string
    {
        return (string) preg_replace('/-[0-9a-f]{6,10}$/i', '', $slug);
    }

    /** GET JSON dari API AsuraScans. */
    private function apiGet(string $path): array
    {
        $url = self::API_BASE . $path;
        $ch = curl_init($url);
        curl_setopt($ch, CURLOPT_RETURNTRANSFER, true);
        curl_setopt($ch, CURLOPT_FOLLOWLOCATION, true);
        curl_setopt($ch, CURLOPT_TIMEOUT, 25);
        curl_setopt($ch, CURLOPT_USERAGENT, "Mozilla/5.0 (Windows NT 10.0; Win64; x64) AppleWebKit/537.36 (KHTML, like Gecko) Chrome/126.0.0.0 Safari/537.36");
        curl_setopt($ch, CURLOPT_HTTPHEADER, [
            "Accept: application/json",
            "Referer: https://asurascans.com/",
        ]);
        $response = curl_exec($ch);
        $httpCode = curl_getinfo($ch, CURLINFO_HTTP_CODE);
        curl_close($ch);

        if ($httpCode !== 200 || !$response) {
            throw new Exception("Gagal memanggil API AsuraScans: $url (HTTP $httpCode)");
        }
        $data = json_decode($response, true);
        if (!is_array($data)) {
            throw new Exception("Response API AsuraScans tidak valid: $url");
        }
        return $data;
    }

    private function httpGet(string $url): string
    {
        $ch = curl_init($url);
        curl_setopt($ch, CURLOPT_RETURNTRANSFER, true);
        curl_setopt($ch, CURLOPT_FOLLOWLOCATION, true);
        curl_setopt($ch, CURLOPT_TIMEOUT, 25);
        curl_setopt($ch, CURLOPT_USERAGENT, "Mozilla/5.0 (Windows NT 10.0; Win64; x64) AppleWebKit/537.36 (KHTML, like Gecko) Chrome/126.0.0.0 Safari/537.36");
        // Cloudflare AsuraScans menolak (403) request tanpa Accept/Referer yg wajar --
        // ini header standar browser, bukan trik bypass challenge.
        curl_setopt($ch, CURLOPT_HTTPHEADER, [
            "Accept: text/html,application/xhtml+xml,application/xml;q=0.9,*/*;q=0.8",
            "Accept-Language: id-ID,id;q=0.9,en;q=0.8",
            "Referer: https://asurascans.com/",
        ]);
        $response = curl_exec($ch);
        $httpCode = curl_getinfo($ch, CURLINFO_HTTP_CODE);
        curl_close($ch);

        if ($httpCode !== 200 || !$response) {
            throw new Exception("Gagal mengambil halaman AsuraScans: $url (HTTP $httpCode). " .
                "Kemungkinan diblokir proteksi anti-bot -- coba lagi nanti atau cek manual di browser.");
        }
        return $response;
    }

    private function diagnosticSnippet(string $html): string
    {
        $text = preg_replace('#<script.*?</script>#is', ' ', $html);
        $text = preg_replace('#<style.*?</style>#is', ' ', (string) $text);
        $text = strip_tags((string) $text);
        $text = preg_replace('/\s+/', ' ', (string) $text);
        return trim(mb_substr(trim((string) $text), 0, 300));
    }

    /** Verifikasi ringan bahwa respons memang halaman AsuraScans asli, bukan halaman block anti-bot. */
    private function assertLooksLikeRealPage(string $html, string $url): void
    {
        if (stripos($html, "asura") === false) {
            throw new Exception(
                "Respons dari $url sepertinya BUKAN halaman AsuraScans asli " .
                "(kemungkinan diblokir proteksi anti-bot atau dialihkan ke halaman lain). " .
                "Cuplikan awal respons: \"" . $this->diagnosticSnippet($html) . "\"."
            );
        }
    }

    public function fetchMangaInfo(string $sourceRef): array
    {
        $seriesData = $this->apiGet("/series/" . rawurlencode($sourceRef));
        // Bentuk respons API TIDAK konsisten: sebagian seri mengembalikan
        // {"series":{...}, "linked_novel":..., ...} di level atas, sebagian lagi
        // dibungkus {"data":{"series":{...}, ...}} (mis. "the-former-pastor-s-otherworldly-life").
        // Terima dua-duanya.
        $series = null;
        if (isset($seriesData["series"]) && is_array($seriesData["series"])) {
            $series = $seriesData["series"];
        } elseif (isset($seriesData["data"]["series"]) && is_array($seriesData["data"]["series"])) {
            $series = $seriesData["data"]["series"];
        }
        if (!is_array($series)) {
            throw new Exception("Manga AsuraScans '$sourceRef' tidak ditemukan.");
        }

        // Daftar chapter terbaru->terlama; ambil nomor TERBESAR (jangan asumsikan urutan).
        $chaptersData = $this->apiGet("/series/" . rawurlencode($sourceRef) . "/chapters");
        $chapters = $chaptersData["data"] ?? [];
        // Jaga-jaga kalau bentuknya ikut dibungkus {"data":{"chapters":[...]}}.
        if (is_array($chapters) && isset($chapters["chapters"]) && is_array($chapters["chapters"])) {
            $chapters = $chapters["chapters"];
        }
        if (!is_array($chapters) || empty($chapters)) {
            throw new Exception("Manga AsuraScans '$sourceRef' tidak punya chapter apapun.");
        }
        $latest = null;
        foreach ($chapters as $ch) {
            if (!isset($ch["number"])) continue;
            if ($latest === null || (float) $ch["number"] > (float) $latest["number"]) $latest = $ch;
        }
        if ($latest === null) {
            throw new Exception("Tidak menemukan nomor chapter di daftar chapter AsuraScans: $sourceRef");
        }

        // alternative_titles berupa string gabungan ("•"), alt_titles berupa array.
        $altTitle = trim((string) ($series["alternative_titles"] ?? ""));
        if ($altTitle === "" && !empty($series["alt_titles"]) && is_array($series["alt_titles"])) {
            $altTitle = implode(" | ", $series["alt_titles"]);
        }

        $description = strip_tags(html_entity_decode((string) ($series["description"] ?? ""), ENT_QUOTES | ENT_HTML5));
        $description = trim(preg_replace('/\s+/', ' ', $description));

        $genreNames = [];
        foreach (($series["genres"] ?? []) as $g) {
            if (!empty($g["name"])) $genreNames[] = $g["name"];
        }

        $latestNumber = (float) $latest["number"];

        return [
            "title" => (string) ($series["title"] ?? $sourceRef),
            "alternative_title" => $altTitle,
            "description" => $description,
            "cover_image_url" => (string) ($series["cover"] ?? ""),
            "latest_chapter_number" => $latestNumber,
            "author" => (string) ($series["author"] ?? ""),
            "artist" => (string) ($series["artist"] ?? ""),
            "genres" => implode(", ", $genreNames),
            "release_year" => (string) ($series["release_year"] ?? ""),
            "rating" => is_numeric($series["rating"] ?? null) ? round((float) $series["rating"], 1) : null,
            // Format ref tetap "{slug}/{nomor}" (lihat catatan di komentar class).
            "latest_chapter_ref" => $sourceRef . "/" . $latest["number"],
        ];
    }

    public function fetchChapterStep(string $sourceRef, string $chapterRef): array
    {
        // chapterRef berformat "{slug}/{nomor}" (lihat catatan di komentar class).
        // Ambil segmen nomor di akhir; fallback ke chapterRef mentah kalau ternyata
        // sudah berupa angka polos saja (kompatibilitas kalau dipanggil manual).
        if (preg_match('#/([\d.]+)$#', $chapterRef, $nm)) {
            $numStr = $nm[1];
        } elseif (preg_match('#^[\d.]+$#', $chapterRef)) {
            $numStr = $chapterRef;
        } else {
            throw new Exception("Format chapter_ref AsuraScans tidak dikenali: $chapterRef");
        }

        $chapterNumber = (float) $numStr;
        if ($chapterNumber <= 0) {
            throw new Exception("chapter_ref tidak valid: $chapterRef");
        }

        // API chapter detail: berisi pages + prev/next sekaligus, jadi tidak perlu
        // request tambahan (dan tidak kena redirect URL bersuffix build).
        $data = $this->apiGet("/series/" . rawurlencode($sourceRef) . "/chapters/" . rawurlencode($numStr));
        $payload = $data["data"] ?? null;
        $chapter = is_array($payload) ? ($payload["chapter"] ?? null) : null;
        if (!is_array($chapter)) {
            throw new Exception("Chapter AsuraScans tidak ditemukan: $chapterRef");
        }

        // pages: array of {"url","width","height"} (bisa juga string URL polos).
        $images = [];
        foreach (($chapter["pages"] ?? []) as $page) {
            $url = is_array($page) ? ($page["url"] ?? null) : $page;
            if (is_string($url) && $url !== "") $images[] = $url;
        }
        if (empty($images)) {
            $gate = (string) ($payload["access_gate"] ?? "");
            if (!empty($payload["is_locked"]) || $gate !== "") {
                throw new Exception("Chapter $chapterRef terkunci (premium/early access) di AsuraScans.");
            }
            throw new Exception("Tidak menemukan gambar chapter di AsuraScans: $chapterRef");
        }

        // prev_chapter.num mis. 30 -> "{slug}/30"; null/kosong di chapter pertama.
        $prevNumber = $payload["prev_chapter"]["number"] ?? null;
        $prevRef = ($prevNumber !== null && $prevNumber !== "" && (float) $prevNumber > 0)
            ? $sourceRef . "/" . $prevNumber
            : null;

        return [
            "chapter_number" => $chapterNumber,
            "chapter_title" => (string) ($chapter["title"] ?? ""),
            "images" => $images,
            "prev_source_chapter_ref" => $prevRef,
        ];
    }

    public function search(string $query, int $page = 1): array
    {
        // AsuraScans search pakai endpoint API yang sama dgn manga/chapter
        // (api.asurascans.com/api/series?search=...).
        // CATATAN: field meta.total di response TIDAK bisa dipercaya (nilainya
        // jauh lebih kecil drpd jumlah item aktual di data[] -- kemungkinan bug
        // di API mereka atau field itu berarti lain). has_more krn itu dihitung
        // heuristik: kalau jumlah item yg kembali == limit yg diminta, anggap
        // masih ada halaman berikutnya.
        $limit = 20;
        $offset = ($page - 1) * $limit;
        $url = "/series?search=" . urlencode($query)
             . "&sort=latest&order=desc&limit=$limit&offset=$offset";

        $data = $this->apiGet($url);
        // API Asura mengembalikan {"data":null,"meta":{...}} kalau query TIDAK ADA
        // hasilnya -- itu respons sukses (kosong), bukan respons invalid. Kontrak
        // MangaSourceInterface: hasil kosong tidak boleh throw.
        if (!array_key_exists("data", $data)) {
            throw new Exception("Response API AsuraScans search tidak valid: " . self::API_BASE . $url);
        }
        $rows = $data["data"];
        if ($rows === null) $rows = [];
        if (!is_array($rows)) {
            throw new Exception("Response API AsuraScans search tidak valid: " . self::API_BASE . $url);
        }

        $items = [];
        foreach ($rows as $m) {
            $latestChapter = null;
            if (!empty($m["latest_chapters"][0]["number"])) {
                $latestChapter = (float) $m["latest_chapters"][0]["number"];
            }

            // "slug" polos (BUKAN public_url) -- konsisten dgn fetchMangaInfo()/
            // fetchChapterStep() yg sudah ada, yg merakit URL dari slug polos.
            $items[] = [
                "ref" => $m["slug"],
                "title" => $m["title"],
                "cover_image_url" => $m["cover"] ?? "",
                "latest_chapter_number" => $latestChapter,
                "rating" => is_numeric($m["rating"] ?? null) ? round((float) $m["rating"], 1) : null,
            ];
        }

        return ["items" => $items, "has_more" => count($items) >= $limit];
    }

    
    public function getTrending(int $limit = 3): array
    {
        $html = $this->httpGet(self::BASE . "/");
        $this->assertLooksLikeRealPage($html, self::BASE . "/");

        // Batasi parsing ke section "Trending Comics" saja, hindari kebawa
        // section lain (Latest Update, Popular, dst) yang markupnya mirip.
        $trendingBlock = $this->sliceBetween($html, "Trending Comics", ["Latest Update", "Popular", "</footer>"]);

        $slides = preg_split('#<div class="embla-trending__slide#i', $trendingBlock);
        array_shift($slides);

        $items = [];
        foreach ($slides as $slide) {
            if (count($items) >= $limit) break;

            if (!preg_match('#href=["\']/comics/([a-z0-9\-]+)["\']#i', $slide, $sm)) continue;
            $slug = $this->stripBuildSuffix($sm[1]);
            if ($slug === "") continue;

            $cover = "";
            if (preg_match('#<img[^>]+src=["\'](https://cdn\.asurascans\.com/asura-images/covers/[^"\']+)["\']#i', $slide, $im)) {
                $cover = $im[1];
            }

            $title = "";
            if (preg_match('#font-bold text-white[^>]*>([^<]+)</span>#i', $slide, $tm)) {
                $title = trim(html_entity_decode($tm[1], ENT_QUOTES | ENT_HTML5));
            }
            if ($title === "") continue;

            $latestChapter = null;
            if (preg_match('#Chapter\s*(?:<!--\s*-->)?\s*([\d.]+)#i', $slide, $cm)) {
                $latestChapter = (float) $cm[1];
            }

            $rating = null;
            if (preg_match('~ml-1 text-xs text-\[#999\][^>]*>\s*([\d.]+)\s*<~i', $slide, $rm)) {
                $rating = (float) $rm[1];
            }

            $items[] = [
                "ref" => $slug,
                "title" => $title,
                "cover_image_url" => $cover,
                "latest_chapter_number" => $latestChapter,
                "rating" => $rating,
            ];
        }
        return $items;
    }

    /** Ambil substring HTML di antara dua penanda teks (dipakai utk membatasi area parsing). */
    private function sliceBetween(string $html, string $startMarker, array $endMarkers): string
    {
        $startPos = stripos($html, $startMarker);
        if ($startPos === false) return $html; // fallback: parse seluruh halaman kalau marker tak ketemu

        $endPos = strlen($html);
        foreach ($endMarkers as $marker) {
            $p = stripos($html, $marker, $startPos);
            if ($p !== false && $p < $endPos) $endPos = $p;
        }
        return substr($html, $startPos, $endPos - $startPos);
    }
}