<?php
declare(strict_types=1);

class MyKochbuch extends IPSModule
{
    public function Create(): void
    {
        parent::Create();

        // DB-Einstellungen (Default auf LXC 208)
        $this->RegisterPropertyString('DBHost', '192.168.178.141');
        $this->RegisterPropertyInteger('DBPort', 3306);
        $this->RegisterPropertyString('DBName', 'mykochbuch');
        $this->RegisterPropertyString('DBUser', 'kochbuch');
        $this->RegisterPropertyString('DBPassword', '');

        // Chefkoch-Importer
        $this->RegisterPropertyString('ChefkochURL', '');
        $this->RegisterPropertyBoolean('OverwriteExisting', true);

        // Status-/Kachel-Variablen
        $this->RegisterVariableInteger('RecipeCount', 'Anzahl Rezepte', '~Valve', 10);
        $this->RegisterVariableString('LastStatus', 'Letzter Status', '', 20);
        $this->RegisterVariableString('LastImportJSON', 'Letzter Import (JSON)', '', 30);

        // Kachel-Visualisierung aktivieren
        $this->SetVisualizationType(1);
    }

    public function ApplyChanges(): void
    {
        parent::ApplyChanges();

        if ($this->TestConnection()) {
            $this->SetStatus(102);
            $this->refreshCountVariable();
            $this->pushStateToVisualization();
        } else {
            $this->SetStatus(201);
        }
    }

    public function GetVisualizationTile(): string
    {
        $html = file_get_contents(__DIR__ . '/module.html');
        if ($html === false) {
            return '<div>module.html konnte nicht geladen werden.</div>';
        }
        return $html;
    }

    public function RequestAction($Ident, $Value): void
    {
        switch ($Ident) {
            case 'ImportChefkoch':
                $this->ImportChefkoch((string)$Value);
                break;
        }
    }

    /**
     * Wird von module.html über window.ipsMessage / symcon-Kachel aufgerufen.
     */
    public function UIRequestAction(string $action, array $payload = []): array
    {
        try {
            switch ($action) {
                case 'init':
                case 'list':
                    $search = (string)($payload['search'] ?? '');
                    $source = (string)($payload['source'] ?? 'all');
                    $recipes = $this->fetchRecipesList($search, $source);
                    return [
                        'ok'      => true,
                        'recipes' => $recipes,
                        'status'  => $this->GetValue('LastStatus'),
                    ];

                case 'get':
                    $id = (int)($payload['id'] ?? 0);
                    if ($id <= 0) {
                        return ['ok' => false, 'error' => 'Ungültige Rezept-ID'];
                    }
                    $recipe = $this->fetchRecipeDetail($id);
                    if ($recipe === null) {
                        return ['ok' => false, 'error' => 'Rezept nicht gefunden'];
                    }
                    return ['ok' => true, 'recipe' => $recipe];

                case 'import':
                    $url = trim((string)($payload['url'] ?? ''));
                    if ($url === '') {
                        return ['ok' => false, 'error' => 'Bitte eine Chefkoch-URL eingeben'];
                    }
                    $recipeId = $this->ImportChefkoch($url);
                    return [
                        'ok'        => true,
                        'recipeId'  => $recipeId,
                        'recipe'    => $this->fetchRecipeDetail($recipeId),
                        'recipes'   => $this->fetchRecipesList('', 'all'),
                        'status'    => $this->GetValue('LastStatus'),
                    ];

                case 'delete':
                    $id = (int)($payload['id'] ?? 0);
                    if ($id <= 0) {
                        return ['ok' => false, 'error' => 'Ungültige Rezept-ID'];
                    }
                    $this->DeleteRecipe($id);
                    return [
                        'ok'      => true,
                        'recipes' => $this->fetchRecipesList('', 'all'),
                        'status'  => $this->GetValue('LastStatus'),
                    ];

                default:
                    return ['ok' => false, 'error' => 'Unbekannte Aktion: ' . $action];
            }
        } catch (Throwable $e) {
            $this->SetValue('LastStatus', 'Fehler: ' . $e->getMessage());
            return ['ok' => false, 'error' => $e->getMessage()];
        }
    }

    public function TestConnection(): bool
    {
        try {
            $pdo = $this->getPDO();
            $pdo->query('SELECT 1');
            return true;
        } catch (Throwable $e) {
            $this->SetValue('LastStatus', 'DB-Fehler: ' . $e->getMessage());
            return false;
        }
    }

    public function ImportChefkoch(string $url): int
    {
        $url = trim($url);
        if ($url === '') {
            throw new InvalidArgumentException('URL darf nicht leer sein.');
        }

        $html = $this->fetchHtml($url);
        $parsed = $this->parseChefkochHtml($html, $url);

        $recipeId = $this->saveRecipeTransaction($parsed, $this->ReadPropertyBoolean('OverwriteExisting'));

        $this->SetValue('LastStatus', sprintf('Importiert: %s (#%d)', $parsed['title'], $recipeId));
        $this->SetValue('LastImportJSON', json_encode([
            'id'           => $recipeId,
            'external_key' => $parsed['external_key'],
            'title'        => $parsed['title'],
            'ingredients'  => count($parsed['ingredients']),
            'steps'        => count($parsed['steps']),
        ], JSON_UNESCAPED_UNICODE));

        $this->refreshCountVariable();
        $this->pushStateToVisualization();

        return $recipeId;
    }

    public function GetRecipes(string $search = '', string $source = 'all'): string
    {
        return json_encode($this->fetchRecipesList($search, $source), JSON_UNESCAPED_UNICODE) ?: '[]';
    }

    public function GetRecipe(int $recipeId): string
    {
        $recipe = $this->fetchRecipeDetail($recipeId);
        return json_encode($recipe, JSON_UNESCAPED_UNICODE) ?: 'null';
    }

    public function DeleteRecipe(int $recipeId): bool
    {
        $pdo = $this->getPDO();
        $stmt = $pdo->prepare('DELETE FROM recipes WHERE id = :id');
        $stmt->execute([':id' => $recipeId]);
        $deleted = $stmt->rowCount() > 0;

        $this->refreshCountVariable();
        $this->SetValue('LastStatus', $deleted ? "Rezept #{$recipeId} gelöscht" : "Rezept #{$recipeId} nicht gefunden");
        $this->pushStateToVisualization();

        return $deleted;
    }

    private function getPDO(): PDO
    {
        $host = $this->ReadPropertyString('DBHost');
        $port = $this->ReadPropertyInteger('DBPort');
        $db   = $this->ReadPropertyString('DBName');
        $user = $this->ReadPropertyString('DBUser');
        $pass = $this->ReadPropertyString('DBPassword');

        $dsn = sprintf('mysql:host=%s;port=%d;dbname=%s;charset=utf8mb4', $host, $port, $db);
        return new PDO($dsn, $user, $pass, [
            PDO::ATTR_ERRMODE            => PDO::ERRMODE_EXCEPTION,
            PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC,
            PDO::ATTR_EMULATE_PREPARES   => false,
        ]);
    }

    private function refreshCountVariable(): void
    {
        try {
            $pdo = $this->getPDO();
            $count = (int)$pdo->query('SELECT COUNT(*) FROM recipes')->fetchColumn();
            $this->SetValue('RecipeCount', $count);
        } catch (Throwable) {
            // Ignorieren bei Verbindungsausfall
        }
    }

    private function pushStateToVisualization(): void
    {
        $payload = json_encode([
            'type'    => 'state',
            'recipes' => $this->fetchRecipesList('', 'all'),
            'status'  => $this->GetValue('LastStatus'),
        ], JSON_UNESCAPED_UNICODE);

        if ($payload !== false) {
            $this->UpdateVisualizationValue($payload);
        }
    }

    private function fetchRecipesList(string $search, string $source): array
    {
        $pdo = $this->getPDO();
        $sql = '
            SELECT
                r.id,
                r.external_key,
                r.title,
                r.source_type,
                r.source_url,
                r.servings_base,
                r.image_path,
                r.video_url,
                r.created_at,
                (SELECT COUNT(*) FROM ingredients i WHERE i.recipe_id = r.id) AS ingredient_count,
                (SELECT COUNT(*) FROM steps s WHERE s.recipe_id = r.id) AS step_count
            FROM recipes r
            WHERE 1=1
        ';
        $params = [];

        if ($source !== '' && $source !== 'all') {
            $sql .= ' AND r.source_type = :source';
            $params[':source'] = $source;
        }

        if ($search !== '') {
            $sql .= ' AND (r.title LIKE :q OR EXISTS (SELECT 1 FROM ingredients i WHERE i.recipe_id = r.id AND i.name LIKE :q2))';
            $params[':q'] = '%' . $search . '%';
            $params[':q2'] = '%' . $search . '%';
        }

        $sql .= ' ORDER BY r.created_at DESC, r.id DESC';

        $stmt = $pdo->prepare($sql);
        $stmt->execute($params);
        return $stmt->fetchAll();
    }

    private function fetchRecipeDetail(int $recipeId): ?array
    {
        $pdo = $this->getPDO();

        $stmt = $pdo->prepare('SELECT * FROM recipes WHERE id = :id');
        $stmt->execute([':id' => $recipeId]);
        $recipe = $stmt->fetch();
        if (!$recipe) {
            return null;
        }

        $stmtIng = $pdo->prepare('
            SELECT id, sort_order, amount, unit, name, group_name
            FROM ingredients
            WHERE recipe_id = :id
            ORDER BY sort_order ASC, id ASC
        ');
        $stmtIng->execute([':id' => $recipeId]);
        $recipe['ingredients'] = $stmtIng->fetchAll();

        $stmtSteps = $pdo->prepare('
            SELECT id, step_number, instruction
            FROM steps
            WHERE recipe_id = :id
            ORDER BY step_number ASC, id ASC
        ');
        $stmtSteps->execute([':id' => $recipeId]);
        $recipe['steps'] = $stmtSteps->fetchAll();

        return $recipe;
    }

    private function saveRecipeTransaction(array $data, bool $overwrite): int
    {
        $pdo = $this->getPDO();
        $pdo->beginTransaction();

        try {
            $stmtFind = $pdo->prepare('SELECT id FROM recipes WHERE external_key = :key');
            $stmtFind->execute([':key' => $data['external_key']]);
            $existingId = $stmtFind->fetchColumn();

            if ($existingId !== false) {
                if (!$overwrite) {
                    $pdo->rollBack();
                    return (int)$existingId;
                }
                $recipeId = (int)$existingId;

                $stmtUpd = $pdo->prepare('
                    UPDATE recipes
                    SET title = :title,
                        source_type = :source_type,
                        source_url = :source_url,
                        servings_base = :servings_base,
                        image_path = :image_path,
                        video_url = :video_url
                    WHERE id = :id
                ');
                $stmtUpd->execute([
                    ':id'            => $recipeId,
                    ':title'         => $data['title'],
                    ':source_type'   => $data['source_type'],
                    ':source_url'    => $data['source_url'],
                    ':servings_base' => $data['servings_base'],
                    ':image_path'    => $data['image_path'],
                    ':video_url'     => $data['video_url'],
                ]);

                $pdo->prepare('DELETE FROM ingredients WHERE recipe_id = :id')->execute([':id' => $recipeId]);
                $pdo->prepare('DELETE FROM steps WHERE recipe_id = :id')->execute([':id' => $recipeId]);
            } else {
                $stmtIns = $pdo->prepare('
                    INSERT INTO recipes
                        (external_key, title, source_type, source_url, servings_base, image_path, video_url)
                    VALUES
                        (:external_key, :title, :source_type, :source_url, :servings_base, :image_path, :video_url)
                ');
                $stmtIns->execute([
                    ':external_key'  => $data['external_key'],
                    ':title'         => $data['title'],
                    ':source_type'   => $data['source_type'],
                    ':source_url'    => $data['source_url'],
                    ':servings_base' => $data['servings_base'],
                    ':image_path'    => $data['image_path'],
                    ':video_url'     => $data['video_url'],
                ]);
                $recipeId = (int)$pdo->lastInsertId();
            }

            $stmtIng = $pdo->prepare('
                INSERT INTO ingredients
                    (recipe_id, sort_order, amount, unit, name, group_name)
                VALUES
                    (:recipe_id, :sort_order, :amount, :unit, :name, :group_name)
            ');
            foreach ($data['ingredients'] as $ing) {
                $stmtIng->execute([
                    ':recipe_id'  => $recipeId,
                    ':sort_order' => $ing['sort_order'],
                    ':amount'     => $ing['amount'],
                    ':unit'       => $ing['unit'],
                    ':name'       => $ing['name'],
                    ':group_name' => $ing['group_name'],
                ]);
            }

            $stmtStep = $pdo->prepare('
                INSERT INTO steps
                    (recipe_id, step_number, instruction)
                VALUES
                    (:recipe_id, :step_number, :instruction)
            ');
            foreach ($data['steps'] as $step) {
                $stmtStep->execute([
                    ':recipe_id'   => $recipeId,
                    ':step_number' => $step['step_number'],
                    ':instruction' => $step['instruction'],
                ]);
            }

            $pdo->commit();
            return $recipeId;
        } catch (Throwable $e) {
            if ($pdo->inTransaction()) {
                $pdo->rollBack();
            }
            throw $e;
        }
    }

    private function fetchHtml(string $url): string
    {
        $ch = curl_init($url);
        curl_setopt_array($ch, [
            CURLOPT_RETURNTRANSFER => true,
            CURLOPT_FOLLOWLOCATION => true,
            CURLOPT_MAXREDIRS      => 5,
            CURLOPT_TIMEOUT        => 20,
            CURLOPT_ENCODING       => '',
            CURLOPT_USERAGENT      => 'Mozilla/5.0 (compatible; MyKochbuch/1.0)',
            CURLOPT_HTTPHEADER     => [
                'Accept: text/html,application/xhtml+xml,application/xml;q=0.9,*/*;q=0.8',
                'Accept-Language: de-DE,de;q=0.9,en;q=0.5',
            ],
        ]);

        $body = curl_exec($ch);
        $code = curl_getinfo($ch, CURLINFO_RESPONSE_CODE);
        $err = curl_error($ch);
        curl_close($ch);

        if ($body === false || $code >= 400) {
            throw new RuntimeException("Chefkoch-Abruf fehlgeschlagen (HTTP {$code}): {$err}");
        }

        return (string)$body;
    }

    private function parseChefkochHtml(string $html, string $url): array
    {
        libxml_use_internal_errors(true);
        $dom = new DOMDocument();
        $dom->loadHTML($html);
        $xpath = new DOMXPath($dom);

        $ld = $this->extractJsonLdRecipe($xpath);

        $externalKey = preg_match('~/rezepte/(\d+)/~', $url, $m)
            ? 'chefkoch:' . $m[1]
            : 'url:' . hash('sha256', $url);

        $title = $this->cleanText((string)($ld['name'] ?? ''));
        if ($title === '') {
            $title = $this->cleanText((string)$xpath->evaluate('string(//h1[1])'));
        }
        if ($title === '') {
            $title = 'Unbenanntes Rezept';
        }

        $servings = 4;
        if (!empty($ld['recipeYield'])) {
            $yield = is_array($ld['recipeYield']) ? $ld['recipeYield'][0] : $ld['recipeYield'];
            if (preg_match('/(\d+)/', (string)$yield, $m)) {
                $servings = max(1, (int)$m[1]);
            }
        }

        $image = null;
        if (!empty($ld['image'])) {
            $img = $ld['image'];
            $candidate = is_array($img) ? ($img['url'] ?? $img[0] ?? '') : (string)$img;
            if ($candidate !== '') {
                $image = mb_substr($candidate, 0, 255);
            }
        }

        $videoUrl = null;
        if (!empty($ld['video']['contentUrl'])) {
            $videoUrl = (string)$ld['video']['contentUrl'];
        } elseif (!empty($ld['video']['embedUrl'])) {
            $videoUrl = (string)$ld['video']['embedUrl'];
        }

        $ingredients = [];
        if (!empty($ld['recipeIngredient']) && is_array($ld['recipeIngredient'])) {
            foreach (array_values($ld['recipeIngredient']) as $idx => $line) {
                $parsedIng = $this->parseIngredientLine($this->cleanText((string)$line));
                $ingredients[] = [
                    'sort_order' => $idx + 1,
                    'amount'     => $parsedIng['amount'],
                    'unit'       => mb_substr($parsedIng['unit'], 0, 100),
                    'name'       => mb_substr($parsedIng['name'], 0, 255),
                    'group_name' => null,
                ];
            }
        }

        $steps = [];
        if (!empty($ld['recipeInstructions'])) {
            $steps = $this->normalizeInstructions($ld['recipeInstructions']);
        }

        return [
            'external_key'  => mb_substr($externalKey, 0, 64),
            'title'         => mb_substr($title, 0, 255),
            'source_type'   => 'chefkoch',
            'source_url'    => $url,
            'servings_base' => $servings,
            'image_path'    => $image,
            'video_url'     => $videoUrl,
            'ingredients'   => $ingredients,
            'steps'         => $steps,
        ];
    }

    private function parseIngredientLine(string $line): array
    {
        $line = $this->cleanText($line);
        if ($line === '') {
            return ['amount' => null, 'unit' => '', 'name' => ''];
        }

        // Brüche wie ½, ¼, ¾ normalisieren
        $line = strtr($line, [
            '½' => '0.5',
            '¼' => '0.25',
            '¾' => '0.75',
            '⅓' => '0.333',
            '⅔' => '0.667',
        ]);

        $amount = null;
        $unit = '';
        $name = $line;

        $units = 'kg|g|mg|ml|l|tl|el|prise|prisen|bund|dose|dosen|pkg\.?|packung|becher|scheibe|scheiben|zehe|zehen|stueck|stück|stk\.?';
        if (preg_match('/^(\d+(?:[.,]\d+)?)\s*(?:' . $units . ')?\s+(.+)$/iu', $line, $m)) {
            $amount = (float)str_replace(',', '.', $m[1]);
            $rest = trim($m[2]);

            if (preg_match('/^(' . $units . ')\b\.?\s*(.*)$/iu', $line, $um)) {
                $unit = mb_substr($um[1], 0, 32);
                $name = trim($um[2]) !== '' ? trim($um[2]) : $rest;
            } else {
                $name = $rest;
            }
        }

        return [
            'amount' => $amount,
            'unit'   => $unit,
            'name'   => $name,
        ];
    }

    private function extractJsonLdRecipe(DOMXPath $xpath): array
    {
        $nodes = $xpath->query('//script[@type="application/ld+json"]');
        if (!$nodes) {
            return [];
        }

        foreach ($nodes as $node) {
            $raw = trim($node->textContent ?? '');
            if ($raw === '') {
                continue;
            }
            $data = json_decode($raw, true);
            if (!is_array($data)) {
                continue;
            }
            $found = $this->findRecipeNode($data);
            if ($found !== null) {
                return $found;
            }
        }

        return [];
    }

    private function findRecipeNode(array $data): ?array
    {
        if (isset($data['@type'])) {
            $types = is_array($data['@type']) ? $data['@type'] : [$data['@type']];
            foreach ($types as $t) {
                if (strcasecmp((string)$t, 'Recipe') === 0) {
                    return $data;
                }
            }
        }

        if (isset($data['@graph']) && is_array($data['@graph'])) {
            foreach ($data['@graph'] as $item) {
                if (is_array($item)) {
                    $res = $this->findRecipeNode($item);
                    if ($res !== null) {
                        return $res;
                    }
                }
            }
        }

        foreach ($data as $value) {
            if (is_array($value)) {
                $res = $this->findRecipeNode($value);
                if ($res !== null) {
                    return $res;
                }
            }
        }

        return null;
    }

    private function normalizeInstructions(mixed $instructions): array
    {
        $result = [];
        $stepNr = 1;

        $walk = function (mixed $item) use (&$walk, &$result, &$stepNr): void {
            if (is_string($item)) {
                $text = $this->cleanText($item);
                if ($text !== '') {
                    $result[] = ['step_number' => $stepNr++, 'instruction' => $text];
                }
                return;
            }
            if (!is_array($item)) {
                return;
            }
            if (isset($item['text'])) {
                $walk($item['text']);
                return;
            }
            if (isset($item['itemListElement']) && is_array($item['itemListElement'])) {
                foreach ($item['itemListElement'] as $sub) {
                    $walk($sub);
                }
                return;
            }
            foreach ($item as $sub) {
                $walk($sub);
            }
        };

        $walk($instructions);
        return $result;
    }

    private function cleanText(string $text): string
    {
        $text = html_entity_decode($text, ENT_QUOTES | ENT_HTML5, 'UTF-8');
        $text = preg_replace('/\s+/u', ' ', $text) ?? $text;
        return trim($text);
    }
}
