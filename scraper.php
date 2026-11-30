<?php
/**
 * NU Multi-Section Notice Scraper -> Backend Sync
 * ==================================================
 * Clean version for GitHub Actions (CLI) + web use.
 * Based on: path/5/php.php — same scraping logic,
 * rewritten so it runs nicely in a cron job.
 *
 * WHAT IT DOES
 *  1. Scrapes https://www.nu.ac.bd/
 *  2. Deduplicates by URL
 *  3. Sorts by postDate DESC, adds serial number (no)
 *  4. POSTs to the backend API
 *
 * HOW TO RUN
 *  CLI (GitHub Actions / local):
 *    SCRAPER_API_KEY=xxx php scraper.php
 *    SCRAPER_API_KEY=xxx php scraper.php --sections=section1,section-3
 *    php scraper.php --api-key=xxx --output=scrape-result.json
 *
 *  Web (optional, for manual test only):
 *    scraper.php?api_key=xxx&sections=section1,section-3
 *
 * SECRETS — READ THIS
 *  - There is NO hardcoded API key in this file. Do NOT add one.
 *  - API key comes ONLY from environment variable SCRAPER_API_KEY
 *    (in GitHub: Repository Secret, in local test: .env file).
 *  - This file is safe to put in a PUBLIC repository.
 *    The secrets live in GitHub Secrets, never in this file.
 *
 * ENVIRONMENT VARIABLES
 *  - SCRAPER_API_KEY   (required) Backend API key, header x-api-key
 *  - BACKEND_POST_URL  (required) Backend scrape endpoint, from GitHub Secret
 *                      Never written in this file.
 *  - SCRAPER_SECTIONS  (optional) Comma list, default:
 *                      section1,section-3,section-4
 *  - OUTPUT_FILE       (optional) Also write the JSON result to this file.
 *                      Example: scrape-result.json
 *
 * SECTIONS
 *  - section1   -> Latest Notice
 *  - section-3  -> Examination
 *  - section-4  -> Admissions
 *  - section-5  -> Office Order
 *  - section-6  -> News / Press Release
 *  - section-7  -> Events
 *
 * EXIT CODES (CLI)
 *  - 0 = success, backend accepted the data
 *  - 1 = missing API key, scrape failed, or backend returned an error
 */

// ---------------- CONFIG ----------------
$BASE_URL = 'https://www.nu.ac.bd/';
$TARGET_URL = 'https://www.nu.ac.bd/';
$DEFAULT_SECTIONS = ['section1', 'section-3', 'section-4'];
$LIMIT_PER_SECTION = 200;

$IS_CLI = (php_sapi_name() === 'cli');

// Load a local .env file for local testing only.
// GitHub Actions does NOT use .env — it uses Secrets (see CREDENTIALS.md).
// .env is in .gitignore and must never be committed.
function loadLocalEnv(): void
{
    $envFile = __DIR__ . '/.env';
    if (!is_file($envFile)) {
        return;
    }
    $lines = file($envFile, FILE_IGNORE_NEW_LINES | FILE_SKIP_EMPTY_LINES);
    if ($lines === false) {
        return;
    }
    foreach ($lines as $line) {
        $line = trim($line);
        if ($line === '' || str_starts_with($line, '#')) {
            continue;
        }
        $parts = explode('=', $line, 2);
        if (count($parts) !== 2) {
            continue;
        }
        $key = trim($parts[0]);
        $value = trim($parts[1], " \t\n\r\0\x0B\"'");
        // Do not override a real environment variable.
        if (getenv($key) === false) {
            putenv($key . '=' . $value);
            $_ENV[$key] = $value;
        }
    }
}

function logMsg(string $msg): void
{
    global $IS_CLI;
    $line = '[' . gmdate('Y-m-d H:i:s') . ' UTC] ' . $msg . PHP_EOL;
    if ($IS_CLI) {
        fwrite(STDERR, $line);
    } else {
        error_log(trim($line));
    }
}

// Parse CLI arguments: --sections=... --api-key=... --output=...
function cliArg(string $name): ?string
{
    global $argv;
    if (!isset($argv) || !is_array($argv)) {
        return null;
    }
    $prefix = '--' . $name . '=';
    foreach ($argv as $arg) {
        if (str_starts_with($arg, $prefix)) {
            return substr($arg, strlen($prefix));
        }
    }
    return null;
}

loadLocalEnv();

$BACKEND_POST_URL = trim((string) getenv('BACKEND_POST_URL'));
if ($BACKEND_POST_URL === '' || filter_var($BACKEND_POST_URL, FILTER_VALIDATE_URL) === false) {
    logMsg('ERROR: BACKEND_POST_URL is missing or not a valid URL. Set the GitHub Secret or the .env value.');
    fail('Missing or invalid BACKEND_POST_URL.', 500);
}

// API key priority: CLI arg > env var > web ?api_key= . Never a hardcoded value.
$API_KEY = cliArg('api-key') ?: getenv('SCRAPER_API_KEY') ?: (isset($_GET['api_key']) ? $_GET['api_key'] : null);
if ($API_KEY === '') {
    $API_KEY = null;
}

if (!$IS_CLI) {
    header('Content-Type: application/json');
}

function fail(string $message, int $httpCode = 500): void
{
    global $IS_CLI;
    $out = ['success' => false, 'message' => $message];
    echo json_encode($out, JSON_UNESCAPED_SLASHES) . PHP_EOL;
    if (!$IS_CLI) {
        http_response_code($httpCode);
    }
    exit(1);
}

if (!$API_KEY) {
    logMsg('ERROR: Missing SCRAPER_API_KEY. Set it as an env var or GitHub Secret.');
    fail("Missing API key. Set SCRAPER_API_KEY env var (GitHub Secret in Actions).", 500);
}

/**
 * Fetch URL content with cURL.
 */
function fetchContent(string $url): string|false
{
    $ch = curl_init();
    curl_setopt($ch, CURLOPT_URL, $url);
    curl_setopt($ch, CURLOPT_RETURNTRANSFER, true);
    curl_setopt($ch, CURLOPT_FOLLOWLOCATION, true);
    curl_setopt($ch, CURLOPT_TIMEOUT, 30);
    curl_setopt($ch, CURLOPT_CONNECTTIMEOUT, 10);
    curl_setopt($ch, CURLOPT_USERAGENT, 'Mozilla/5.0 (NU Notice Scraper; GitHub Actions)');
    $data = curl_exec($ch);
    $err = curl_error($ch);
    $code = (int) curl_getinfo($ch, CURLINFO_HTTP_CODE);
    curl_close($ch);
    if ($data === false || $data === '' || $code >= 400) {
        logMsg('ERROR: fetch failed for ' . $url . ' (HTTP ' . $code . ') ' . $err);
        return false;
    }
    return $data;
}

/**
 * Scrape notices from the given sections.
 */
function scrapeSections(array $sections, int $limit): array
{
    global $BASE_URL, $TARGET_URL;

    $html = fetchContent($TARGET_URL);
    if ($html === false) {
        return [];
    }

    $dom = new DOMDocument();
    @$dom->loadHTML($html); // Suppress warnings for malformed HTML
    $xpath = new DOMXPath($dom);
    $noticeMap = [];

    foreach ($sections as $sectionId) {
        $sectionId = trim($sectionId);
        if ($sectionId === '') {
            continue;
        }
        $query = sprintf(
            "//section[@id='%s']//table[contains(@class, 'customListTable')]//tbody//tr",
            $sectionId
        );
        $rows = $xpath->query($query);
        if ($rows === false) {
            continue;
        }
        $count = 0;
        foreach ($rows as $row) {
            if ($count >= $limit) {
                break;
            }
            $tds = $xpath->query('td', $row);
            if ($tds->length !== 2) {
                continue;
            }
            $aTag = $xpath->query('a', $tds->item(0))->item(0);
            if (!$aTag) {
                continue;
            }
            $href = $aTag->getAttribute('href');
            if (!$href) {
                continue;
            }
            $title = trim($aTag->textContent);
            $url = $BASE_URL . $href;
            $postDate = trim($tds->item(1)->textContent);

            $notice = [
                'title' => $title,
                'url' => $url,
                'postDate' => $postDate,
                'source' => 'Github Workflow | php Script',
            ];

            // Deduplicate by URL, keep the newest date.
            if (!isset($noticeMap[$url])) {
                $noticeMap[$url] = $notice;
            } else {
                $existing = $noticeMap[$url];
                if (strtotime($notice['postDate']) > strtotime($existing['postDate'])) {
                    $noticeMap[$url] = $notice;
                }
            }
            $count++;
        }
        logMsg('Section ' . $sectionId . ': ' . $count . ' rows read.');
    }

    $data = array_values($noticeMap);
    usort($data, function ($a, $b) {
        return strtotime($b['postDate']) - strtotime($a['postDate']);
    });

    $result = [];
    foreach ($data as $index => $n) {
        $n['no'] = $index + 1;
        $result[] = $n;
    }
    return $result;
}

/**
 * POST notices to the backend. Returns [http_code, decoded_body, error].
 */
function postToBackend(array $notices, string $apiKey): array
{
    global $BACKEND_POST_URL;

    $payload = json_encode(['notices' => $notices]);
    $ch = curl_init($BACKEND_POST_URL);
    curl_setopt($ch, CURLOPT_RETURNTRANSFER, true);
    curl_setopt($ch, CURLOPT_POST, true);
    curl_setopt($ch, CURLOPT_POSTFIELDS, $payload);
    curl_setopt($ch, CURLOPT_TIMEOUT, 30);
    curl_setopt($ch, CURLOPT_HTTPHEADER, [
        'Content-Type: application/json',
        'x-api-key: ' . $apiKey,
    ]);
    $response = curl_exec($ch);
    $error = curl_error($ch);
    $code = (int) curl_getinfo($ch, CURLINFO_HTTP_CODE);
    curl_close($ch);

    if ($response === false) {
        return [$code, null, $error ?: 'cURL failed'];
    }
    return [$code, json_decode($response, true), null];
}

// ---------------- MAIN EXECUTION ----------------
try {
    // Sections priority: CLI arg > env var > web ?sections= > default.
    $sectionsInput = cliArg('sections')
        ?: getenv('SCRAPER_SECTIONS')
        ?: (isset($_GET['sections']) ? $_GET['sections'] : null);
    $sections = $sectionsInput ? explode(',', $sectionsInput) : $DEFAULT_SECTIONS;

    logMsg('Scraping sections: ' . implode(', ', $sections));
    $notices = scrapeSections($sections, $LIMIT_PER_SECTION);
    logMsg('Total unique notices: ' . count($notices));

    if (count($notices) === 0) {
        fail('Scrape returned 0 notices. NU site may be down or its HTML changed.');
    }

    [$httpCode, $backendResponse, $backendError] = postToBackend($notices, $API_KEY);

    if ($backendError !== null || $httpCode >= 400) {
        logMsg('ERROR: backend POST failed (HTTP ' . $httpCode . ') ' . ($backendError ?? ''));
        fail('Backend POST failed (HTTP ' . $httpCode . ').');
    }

    $out = [
        'success' => true,
        'total' => count($notices),
        'scraped_at' => gmdate('Y-m-d\TH:i:s\Z'),
        'backend' => $backendResponse,
    ];
    $json = json_encode($out, JSON_UNESCAPED_SLASHES | JSON_PRETTY_PRINT);
    echo $json . PHP_EOL;

    // Optional: also write the result to a file.
    $outputFile = cliArg('output') ?: getenv('OUTPUT_FILE') ?: null;
    if ($outputFile) {
        file_put_contents($outputFile, $json . PHP_EOL);
        logMsg('Result written to ' . $outputFile);
    }

    logMsg('Done. Backend HTTP ' . $httpCode . '.');
    exit(0);
} catch (Throwable $e) {
    logMsg('ERROR: ' . $e->getMessage());
    fail($e->getMessage());
}
