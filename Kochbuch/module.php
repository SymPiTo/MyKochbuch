<?php

declare(strict_types=1);

class MyKochbuch extends IPSModuleStrict
{
    private const HOOK_NAME = 'mykochbuch-img';
    private const HOOK_PATH = '/hook/' . self::HOOK_NAME;
    private const DEFAULT_CATEGORIES = ['Essen', 'Backen', 'Eis', 'Brot'];
    private const MAX_IMAGE_BYTES = 10 * 1024 * 1024;

    public function Create(): void
    {
        parent::Create();

        $this->SetVisualizationType(1);

        $this->RegisterPropertyString('DBHost', '192.168.178.141');
        $this->RegisterPropertyInteger('DBPort', 3306);
        $this->RegisterPropertyString('DBName', 'mykochbuch');
        $this->RegisterPropertyString('DBUser', 'kochbuch');
        $this->RegisterPropertyString('DBPassword', '');

        $this->RegisterPropertyString('Categories', implode(', ', self::DEFAULT_CATEGORIES));

        $this->RegisterPropertyString('ChefkochURL', '');
        $this->RegisterPropertyBoolean('OverwriteExisting', false);

        $this->RegisterPropertyString('ImageCacheDir', '/var/lib/symcon/user/mykochbuch/images');
        $this->RegisterPropertyString('ImageBaseUrl', self::HOOK_PATH);

        $this->RegisterAttributeString('RecipesCache', '[]');

        $this->RegisterHook(self::HOOK_NAME);
    }

    public function ApplyChanges(): void
    {
        parent::ApplyChanges();

        $this->SetVisualizationType(1);
        $this->RegisterHook(self::HOOK_NAME);

        $cacheDir = trim($this->ReadPropertyString('ImageCacheDir'));
        if ($cacheDir !== '' && !is_dir($cacheDir)) {
            @mkdir($cacheDir, 0775, true);
        }

        $this->RefreshRecipes();
    }

    public function GetConfigurationForm(): string
    {
        $formPath = __DIR__ . '/form.json';
        if (is_file($formPath)) {
            return (string)file_get_contents($formPath);
        }
        return '{}';
    }

    public function GetVisualizationTile(): string
    {
        $modulePath = __DIR__ . '/module.html';
        if (!is_readable($modulePath)) {
            return '';
        }

        $module = (string)file_get_contents($modulePath);
        if ($module === '') {
            return '';
        }

        $cached = $this->ReadAttributeString('RecipesCache');
        if ($cached === '' || $cached === '[]') {
            $cached = $this->RefreshRecipes();
        }

        $safeJson = json_encode(
            $cached,
            JSON_HEX_TAG | JSON_HEX_APOS | JSON_HEX_QUOT | JSON_HEX_AMP
        );

        $bootstrap = '<script>
    (function () {
        const initialRaw = ' . ($safeJson !== false ? $safeJson : '"{\\"imageBaseUrl\\":\\"/hook/mykochbuch-img\\",\\"categories\\":[\\"Essen\\",\\"Backen\\",\\"Eis\\",\\"Brot\\"],\\"recipes\\":[]}"') . ';
        function pushInitial() {
            if (typeof window.handleMessage === "function") {
                window.handleMessage(initialRaw);
            }
        }
        if (document.readyState === "loading") {
            document.addEventListener("DOMContentLoaded", pushInitial, { once: true });
        } else {
            pushInitial();
        }
    })();
    </script>';

        return $module . $bootstrap;
    }

    public function ReceiveUIEvent(string $Ident, string $Data): void
    {
        if ($Ident === 'UIRequestData') {
            $this->UIRequestData();
            return;
        }

        if ($Ident === 'UISetCategory') {
            $payload = json_decode($Data, true);
            if (!is_array($payload)) {
                return;
            }
            $recipeId = (int)($payload['id'] ?? 0);
            $category = (string)($payload['category'] ?? '');
            if ($recipeId > 0 && $category !== '') {
                $this->SetRecipeCategory($recipeId, $category);
            }
        }
    }

    public function TestConnection(): bool
    {
        $db = null;
        try {
            $db = $this->getMysqliConnection();
            $db->query('SELECT 1');
            return true;
        } catch (Throwable $e) {
            $this->SendDebug('DBError', $e->getMessage(), 0);
            return false;
        } finally {
            if ($db instanceof mysqli) {
                $db->close();
            }
        }
    }

    public function SetRecipeCategory(int $recipeId, string $category): bool
    {
        if ($recipeId <= 0) {
            return false;
        }

        $normalized = $this->normalizeCategory($category);
        $db = null;

        try {
            $db = $this->getMysqliConnection();
            $stmt = $db->prepare('UPDATE recipes SET category = ? WHERE id = ?');
            $stmt->bind_param('si', $normalized, $recipeId);
            $stmt->execute();
            $stmt->close();

            $this->RefreshRecipes();
            return true;
        } catch (Throwable $e) {
            $this->SendDebug('SetCategoryError', $e->getMessage(), 0);
            return false;
        } finally {
            if ($db instanceof mysqli) {
                $db->close();
            }
        }
    }

    public function RefreshRecipes(): string
    {
        $recipes = [];
        $categories = $this->getConfiguredCategories();
        $db = null;

        try {
            $db = $this->getMysqliConnection();
            $result = $db->query(
                'SELECT id, external_key, title, source_type, category, source_url, servings_base, image_path, video_url, created_at
                 FROM recipes
                 ORDER BY id DESC'
            );

            while ($result instanceof mysqli_result && ($row = $result->fetch_assoc()) !== null) {
                $storedPath = (string)($row['image_path'] ?? '');
                $recipes[] = [
                    'id'               => (int)$row['id'],
                    'external_key'     => (string)($row['external_key'] ?? ''),
                    'title'            => $this->cleanRecipeTitle((string)$row['title']),
                    'source_type'      => (string)($row['source_type'] ?? 'manual'),
                    'category'         => $this->normalizeCategory((string)($row['category'] ?? ''), $categories),
                    'source_url'       => (string)($row['source_url'] ?? ''),
                    'servings_base'    => max(1, (int)($row['servings_base'] ?? 4)),
                    'image_path'       => $storedPath,
                    'image_url'        => $this->buildImageUrl($storedPath),
                    'video_url'        => (string)($row['video_url'] ?? ''),
                    'created_at'       => (string)($row['created_at'] ?? ''),
                    'ingredient_items' => [],
                    'instructions'     => '',
                ];
            }

            if (count($recipes) > 0) {
                $recipeIds = array_values(array_unique(array_map(
                    static fn(array $r): int => (int)$r['id'],
                    $recipes
                )));
                $inClause = implode(',', $recipeIds);

                $ingredientItemsByRecipe = [];
                $ingResult = $db->query(
                    "SELECT recipe_id, amount, unit, name, group_name
                     FROM ingredients
                     WHERE recipe_id IN ({$inClause})
                     ORDER BY recipe_id ASC, sort_order ASC, id ASC"
                );
                while ($ingResult instanceof mysqli_result && ($row = $ingResult->fetch_assoc()) !== null) {
                    $rid = (int)$row['recipe_id'];
                    $group = trim((string)($row['group_name'] ?? ''));
                    $unit = trim((string)($row['unit'] ?? ''));
                    $name = trim((string)($row['name'] ?? ''));
                    $amountNum = $row['amount'] !== null && $row['amount'] !== '' ? (float)$row['amount'] : null;

                    if ($unit === '' && $name === '' && $amountNum === null) {
                        continue;
                    }

                    $ingredientItemsByRecipe[$rid][] = [
                        'group_name' => $group,
                        'amount'     => $amountNum,
                        'unit'       => $unit,
                        'name'       => $name,
                    ];
                }

                $stepsByRecipe = [];
                $stepResult = $db->query(
                    "SELECT recipe_id, step_number, instruction
                     FROM steps
                     WHERE recipe_id IN ({$inClause})
                     ORDER BY recipe_id ASC, step_number ASC, id ASC"
                );
                while ($stepResult instanceof mysqli_result && ($row = $stepResult->fetch_assoc()) !== null) {
                    $rid = (int)$row['recipe_id'];
                    $num = (int)$row['step_number'];
                    $text = trim((string)($row['instruction'] ?? ''));
                    if ($text === '') {
                        continue;
                    }
                    $stepsByRecipe[$rid][] = ($num > 0 ? "{$num}. " : '') . $text;
                }

                foreach ($recipes as &$recipe) {
                    $rid = (int)$recipe['id'];
                    $recipe['ingredient_items'] = $ingredientItemsByRecipe[$rid] ?? [];
                    $recipe['instructions'] = implode("\n\n", $stepsByRecipe[$rid] ?? []);
                }
                unset($recipe);
            }

            $this->SetStatus(102);
        } catch (Throwable $e) {
            $this->SendDebug('RefreshRecipesError', $e->getMessage(), 0);
            $this->SetStatus(201);
        } finally {
            if ($db instanceof mysqli) {
                $db->close();
            }
        }

        $payload = json_encode([
            'imageBaseUrl' => $this->getEffectiveImageBaseUrl(),
            'categories'   => $categories,
            'recipes'      => $recipes,
        ], JSON_UNESCAPED_UNICODE);

        $json = is_string($payload)
            ? $payload
            : '{"imageBaseUrl":"/hook/mykochbuch-img","categories":["Essen","Backen","Eis","Brot"],"recipes":[]}';

        $this->WriteAttributeString('RecipesCache', $json);
        $this->UpdateVisualizationValue($json);

        return $json;
    }

    public function ImportChefkoch(string $url = ''): bool
    {
        $targetUrl = trim($url) !== '' ? trim($url) : trim($this->ReadPropertyString('ChefkochURL'));
        if ($targetUrl === '' || !preg_match('#^https?://#i', $targetUrl)) {
            $this->SendDebug('ImportChefkoch', 'Ungueltige oder fehlende URL.', 0);
            return false;
        }

        $html = $this->httpGet($targetUrl, 2 * 1024 * 1024);
        if ($html === null || $html === '') {
            $this->SendDebug('ImportChefkoch', 'HTML konnte nicht geladen werden.', 0);
            return false;
        }

        $recipe = $this->parseChefkochHtml($html, $targetUrl);
        if ($recipe === null) {
            $this->SendDebug('ImportChefkoch', 'Rezeptdaten konnten nicht geparst werden.', 0);
            return false;
        }

        $externalKey = $this->buildExternalKey($targetUrl);
        $sourceType = str_contains(strtolower($targetUrl), 'chefkoch.') ? 'chefkoch' : 'web';

        $localFilename = '';
        if (!empty($recipe['image_source_url'])) {
            $localFilename = $this->downloadRecipeImage(
                (string)$recipe['image_source_url'],
                (string)$recipe['title']
            ) ?? '';
        }

        $storedImagePath = $localFilename !== ''
            ? $this->getEffectiveImageBaseUrl() . '/' . $localFilename
            : '';

        $db = null;
        try {
            $db = $this->getMysqliConnection();
            $overwrite = $this->ReadPropertyBoolean('OverwriteExisting');

            $stmtCheck = $db->prepare(
                'SELECT id, image_path
                 FROM recipes
                 WHERE external_key = ? OR source_url = ?
                 ORDER BY id ASC
                 LIMIT 1'
            );
            $stmtCheck->bind_param('ss', $externalKey, $targetUrl);
            $stmtCheck->execute();
            $resultCheck = $stmtCheck->get_result();
            $existing = $resultCheck instanceof mysqli_result ? $resultCheck->fetch_assoc() : null;
            $stmtCheck->close();

            $title = (string)$recipe['title'];
            $servingsBase = max(1, (int)$recipe['servings_base']);

            if (is_array($existing)) {
                $existingId = (int)$existing['id'];
                $existingImagePath = (string)($existing['image_path'] ?? '');

                if (!$overwrite) {
                    if ($existingImagePath === '' && $storedImagePath !== '') {
                        $stmtImg = $db->prepare('UPDATE recipes SET image_path = ? WHERE id = ?');
                        $stmtImg->bind_param('si', $storedImagePath, $existingId);
                        $stmtImg->execute();
                        $stmtImg->close();
                    }
                    $this->RefreshRecipes();
                    return true;
                }

                $finalImagePath = $storedImagePath !== '' ? $storedImagePath : $existingImagePath;

                $stmtUpdate = $db->prepare(
                    'UPDATE recipes
                     SET external_key = ?,
                         title = ?,
                         source_type = ?,
                         source_url = ?,
                         servings_base = ?,
                         image_path = ?
                     WHERE id = ?'
                );
                $stmtUpdate->bind_param(
                    'ssssisi',
                    $externalKey,
                    $title,
                    $sourceType,
                    $targetUrl,
                    $servingsBase,
                    $finalImagePath,
                    $existingId
                );
                $stmtUpdate->execute();
                $stmtUpdate->close();
            } else {
                $stmtInsert = $db->prepare(
                    'INSERT INTO recipes
                        (external_key, title, source_type, category, source_url, servings_base, image_path)
                     VALUES
                        (?, ?, ?, ?, ?, ?, ?)'
                );
                $categories = $this->getConfiguredCategories();
                $defaultCategory = $categories[0] ?? 'Essen';
                $imageValue = $storedImagePath !== '' ? $storedImagePath : null;
                $stmtInsert->bind_param(
                    'sssssis',
                    $externalKey,
                    $title,
                    $sourceType,
                    $defaultCategory,
                    $targetUrl,
                    $servingsBase,
                    $imageValue
                );
                $stmtInsert->execute();
                $stmtInsert->close();
            }

            $this->RefreshRecipes();
            return true;
        } catch (Throwable $e) {
            $this->SendDebug('ImportDBError', $e->getMessage(), 0);
            return false;
        } finally {
            if ($db instanceof mysqli) {
                $db->close();
            }
        }
    }

    public function UIRequestData(): void
    {
        $cached = $this->ReadAttributeString('RecipesCache');
        if ($cached === '' || $cached === '[]') {
            $cached = $this->RefreshRecipes();
        }
        $this->UpdateVisualizationValue($cached);
    }

    public function ProcessHookData(): void
    {
        while (ob_get_level() > 0) {
            @ob_end_clean();
        }

        $uri = $_SERVER['REQUEST_URI'] ?? '';
        $path = (string)(parse_url($uri, PHP_URL_PATH) ?? '');
        $file = basename($path);

        if (!preg_match('/^[a-zA-Z0-9._-]+\.(jpe?g|png|webp|gif)$/i', $file)) {
            http_response_code(400);
            header('Content-Type: text/plain; charset=utf-8');
            echo 'Ungueltiger Dateiname';
            return;
        }

        $baseDir = rtrim(trim($this->ReadPropertyString('ImageCacheDir')), '/');
        $realBase = $baseDir !== '' ? realpath($baseDir) : false;
        $realFile = $realBase !== false ? realpath($realBase . DIRECTORY_SEPARATOR . $file) : false;

        if (
            $realBase === false ||
            $realFile === false ||
            !str_starts_with($realFile, $realBase . DIRECTORY_SEPARATOR) ||
            !is_file($realFile)
        ) {
            http_response_code(404);
            header('Content-Type: text/plain; charset=utf-8');
            echo 'Bild nicht gefunden';
            return;
        }

        $mime = $this->detectImageMimeFromFile($realFile, $file);
        if ($mime === null) {
            http_response_code(403);
            header('Content-Type: text/plain; charset=utf-8');
            echo 'Kein gueltiges Bild';
            return;
        }

        $size = filesize($realFile);
        $handle = @fopen($realFile, 'rb');
        if ($handle === false) {
            http_response_code(500);
            header('Content-Type: text/plain; charset=utf-8');
            echo 'Lesefehler';
            return;
        }

        http_response_code(200);
        header('Content-Type: ' . $mime);
        if ($size !== false) {
            header('Content-Length: ' . (string)$size);
        }
        header('Cache-Control: public, max-age=86400');
        header('X-Content-Type-Options: nosniff');
        fpassthru($handle);
        fclose($handle);
    }

    /**
     * @return list<string>
     */
    private function getConfiguredCategories(): array
    {
        $raw = trim($this->ReadPropertyString('Categories'));
        if ($raw === '') {
            return self::DEFAULT_CATEGORIES;
        }

        $parts = preg_split('/[,;\r\n]+/', $raw) ?: [];
        $result = [];
        $seen = [];

        foreach ($parts as $part) {
            $name = trim(preg_replace('/\s+/u', ' ', $part) ?? $part);
            if ($name === '' || strcasecmp($name, 'Alle') === 0) {
                continue;
            }
            $name = mb_substr($name, 0, 32);
            $key = mb_strtolower($name);
            if (isset($seen[$key])) {
                continue;
            }
            $seen[$key] = true;
            $result[] = $name;
        }

        return count($result) > 0 ? $result : self::DEFAULT_CATEGORIES;
    }

    /**
     * @param list<string>|null $allowedCategories
     */
    private function normalizeCategory(string $category, ?array $allowedCategories = null): string
    {
        $categories = $allowedCategories ?? $this->getConfiguredCategories();
        $trimmed = trim($category);

        foreach ($categories as $allowed) {
            if (strcasecmp($trimmed, $allowed) === 0) {
                return $allowed;
            }
        }

        return $categories[0] ?? 'Essen';
    }

    private function cleanRecipeTitle(string $title): string
    {
        $clean = trim(html_entity_decode(strip_tags($title), ENT_QUOTES | ENT_HTML5));
        $clean = preg_replace('/\s+/u', ' ', $clean) ?? $clean;
        $clean = preg_replace('/\s+von\s+[^\s].{0,60}$/iu', '', $clean) ?? $clean;
        $clean = preg_replace('/\s*[–—|-]\s*chefkoch.*$/iu', '', $clean) ?? $clean;
        return trim($clean);
    }

    private function buildExternalKey(string $url): string
    {
        if (preg_match('#chefkoch\.de/rezepte/(\d+)#i', $url, $m)) {
            return 'chefkoch:' . $m[1];
        }
        return 'url:' . substr(sha1($url), 0, 32);
    }

    private function detectImageMimeFromFile(string $filePath, string $fallbackName = ''): ?string
    {
        if (class_exists('finfo')) {
            $finfo = new finfo(FILEINFO_MIME_TYPE);
            $mime = (string)$finfo->file($filePath);
            if (in_array($mime, ['image/jpeg', 'image/png', 'image/webp', 'image/gif'], true)) {
                return $mime;
            }
        }

        if (function_exists('getimagesize')) {
            $info = @getimagesize($filePath);
            if (is_array($info) && !empty($info['mime'])) {
                $mime = (string)$info['mime'];
                if (in_array($mime, ['image/jpeg', 'image/png', 'image/webp', 'image/gif'], true)) {
                    return $mime;
                }
            }
        }

        $ext = strtolower(pathinfo($fallbackName, PATHINFO_EXTENSION));
        return match ($ext) {
            'jpg', 'jpeg' => 'image/jpeg',
            'png'         => 'image/png',
            'webp'        => 'image/webp',
            'gif'         => 'image/gif',
            default       => null,
        };
    }

    private function detectImageMimeFromBinary(string $binary, string $fallbackName = ''): ?string
    {
        if (class_exists('finfo')) {
            $finfo = new finfo(FILEINFO_MIME_TYPE);
            $mime = (string)$finfo->buffer($binary);
            if (in_array($mime, ['image/jpeg', 'image/png', 'image/webp', 'image/gif'], true)) {
                return $mime;
            }
        }

        if (function_exists('getimagesizefromstring')) {
            $info = @getimagesizefromstring($binary);
            if (is_array($info) && !empty($info['mime'])) {
                $mime = (string)$info['mime'];
                if (in_array($mime, ['image/jpeg', 'image/png', 'image/webp', 'image/gif'], true)) {
                    return $mime;
                }
            }
        }

        $ext = strtolower(pathinfo($fallbackName, PATHINFO_EXTENSION));
        return match ($ext) {
            'jpg', 'jpeg' => 'image/jpeg',
            'png'         => 'image/png',
            'webp'        => 'image/webp',
            'gif'         => 'image/gif',
            default       => null,
        };
    }

    private function getMysqliConnection(): mysqli
    {
        $host = trim($this->ReadPropertyString('DBHost'));
        $port = $this->ReadPropertyInteger('DBPort');
        $database = trim($this->ReadPropertyString('DBName'));
        $user = $this->ReadPropertyString('DBUser');
        $password = $this->ReadPropertyString('DBPassword');

        mysqli_report(MYSQLI_REPORT_ERROR | MYSQLI_REPORT_STRICT);

        $db = new mysqli($host, $user, $password, $database, $port);
        $db->set_charset('utf8mb4');
        return $db;
    }

    private function getEffectiveImageBaseUrl(): string
    {
        $baseUrl = rtrim(trim($this->ReadPropertyString('ImageBaseUrl')), '/');
        return $baseUrl !== '' ? $baseUrl : self::HOOK_PATH;
    }

    private function buildImageUrl(string $storedPath): string
    {
        $trimmed = trim($storedPath);
        if ($trimmed === '') {
            return '';
        }

        if (preg_match('#^https?://#i', $trimmed)) {
            return $trimmed;
        }

        $file = basename((string)(parse_url($trimmed, PHP_URL_PATH) ?? $trimmed));
        if ($file === '' || $file === '.' || $file === '..') {
            return '';
        }

        return $this->getEffectiveImageBaseUrl() . '/' . rawurlencode($file);
    }

    private function downloadRecipeImage(string $imageUrl, string $title): ?string
    {
        $cacheDir = rtrim(trim($this->ReadPropertyString('ImageCacheDir')), '/');
        if ($cacheDir === '') {
            return null;
        }

        if (!is_dir($cacheDir) && !@mkdir($cacheDir, 0775, true)) {
            $this->SendDebug('ImageCache', 'Verzeichnis konnte nicht erstellt werden: ' . $cacheDir, 0);
            return null;
        }

        $binary = $this->httpGet($imageUrl, self::MAX_IMAGE_BYTES);
        if ($binary === null || $binary === '') {
            return null;
        }

        $mime = $this->detectImageMimeFromBinary($binary, (string)parse_url($imageUrl, PHP_URL_PATH));

        $extMap = [
            'image/jpeg' => 'jpg',
            'image/png'  => 'png',
            'image/webp' => 'webp',
            'image/gif'  => 'gif',
        ];

        $ext = $mime !== null ? ($extMap[$mime] ?? null) : null;
        if ($ext === null) {
            $this->SendDebug('ImageCache', 'Nicht unterstuetzter MIME-Typ: ' . (string)$mime, 0);
            return null;
        }

        $slug = preg_replace('/[^a-zA-Z0-9_-]+/', '_', strtolower($title)) ?? 'recipe';
        $slug = trim(substr($slug, 0, 48), '_');
        if ($slug === '') {
            $slug = 'recipe';
        }

        $hash = substr(sha1($imageUrl), 0, 10);
        $filename = $slug . '_' . $hash . '.' . $ext;
        $fullPath = $cacheDir . DIRECTORY_SEPARATOR . $filename;

        if (file_put_contents($fullPath, $binary) === false) {
            $this->SendDebug('ImageCache', 'Schreiben fehlgeschlagen: ' . $fullPath, 0);
            return null;
        }

        @chmod($fullPath, 0664);
        return $filename;
    }

    private function httpGet(string $url, int $maxBytes = 5242880): ?string
    {
        if (function_exists('curl_init')) {
            $ch = curl_init($url);
            if ($ch !== false) {
                $buffer = '';
                curl_setopt_array($ch, [
                    CURLOPT_RETURNTRANSFER => false,
                    CURLOPT_FOLLOWLOCATION => true,
                    CURLOPT_MAXREDIRS      => 5,
                    CURLOPT_TIMEOUT        => 15,
                    CURLOPT_CONNECTTIMEOUT => 8,
                    CURLOPT_USERAGENT      => 'Mozilla/5.0 (compatible; MyKochbuch/1.0)',
                    CURLOPT_SSL_VERIFYPEER => true,
                    CURLOPT_SSL_VERIFYHOST => 2,
                    CURLOPT_WRITEFUNCTION  => static function ($ch, string $chunk) use (&$buffer, $maxBytes): int {
                        $buffer .= $chunk;
                        if (strlen($buffer) > $maxBytes) {
                            return 0;
                        }
                        return strlen($chunk);
                    },
                ]);
                $ok = curl_exec($ch);
                $code = (int)curl_getinfo($ch, CURLINFO_RESPONSE_CODE);
                curl_close($ch);
                if ($ok === true && $code >= 200 && $code < 300 && strlen($buffer) <= $maxBytes) {
                    return $buffer;
                }
                return null;
            }
        }

        $context = stream_context_create([
            'http' => [
                'method'          => 'GET',
                'timeout'         => 15,
                'follow_location' => 1,
                'max_redirects'   => 5,
                'header'          => "User-Agent: Mozilla/5.0 (compatible; MyKochbuch/1.0)\r\nAccept: */*\r\n",
            ],
            'ssl' => [
                'verify_peer'      => true,
                'verify_peer_name' => true,
            ],
        ]);

        $data = @file_get_contents($url, false, $context, 0, $maxBytes);
        return is_string($data) ? $data : null;
    }

    /**
     * @return array<string, mixed>|null
     */
    private function parseChefkochHtml(string $html, string $url): ?array
    {
        $title = '';
        $imageUrl = '';
        $servingsBase = 4;

        if (preg_match_all('/<script[^>]*type=["\']application\/ld\+json["\'][^>]*>(.*?)<\/script>/is', $html, $matches)) {
            foreach ($matches[1] as $rawJson) {
                $decoded = json_decode(html_entity_decode(trim($rawJson), ENT_QUOTES | ENT_HTML5), true);
                if (!is_array($decoded)) {
                    continue;
                }

                $candidates = isset($decoded['@graph']) && is_array($decoded['@graph'])
                    ? $decoded['@graph']
                    : [$decoded];

                foreach ($candidates as $node) {
                    if (!is_array($node)) {
                        continue;
                    }
                    $type = $node['@type'] ?? '';
                    $isRecipe = $type === 'Recipe' || (is_array($type) && in_array('Recipe', $type, true));
                    if (!$isRecipe) {
                        continue;
                    }

                    $title = $this->cleanRecipeTitle((string)($node['name'] ?? ''));

                    $img = $node['image'] ?? '';
                    if (is_array($img)) {
                        $imageUrl = (string)($img[0]['url'] ?? $img[0] ?? '');
                    } elseif (is_string($img)) {
                        $imageUrl = $img;
                    }

                    if (isset($node['recipeYield'])) {
                        $yieldRaw = is_array($node['recipeYield']) ? (string)($node['recipeYield'][0] ?? '') : (string)$node['recipeYield'];
                        if (preg_match('/\d+/', $yieldRaw, $m)) {
                            $servingsBase = max(1, (int)$m[0]);
                        }
                    }

                    break 2;
                }
            }
        }

        if ($title === '' && preg_match('/<h1[^>]*>(.*?)<\/h1>/is', $html, $m)) {
            $title = $this->cleanRecipeTitle($m[1]);
        }

        if ($imageUrl === '' && preg_match('/<meta[^>]+property=["\']og:image["\'][^>]+content=["\']([^"\']+)["\']/i', $html, $m)) {
            $imageUrl = html_entity_decode($m[1], ENT_QUOTES | ENT_HTML5);
        }

        if ($title === '') {
            return null;
        }

        return [
            'title'            => $title,
            'source_url'       => $url,
            'image_source_url' => $imageUrl,
            'servings_base'    => $servingsBase,
        ];
    }
}