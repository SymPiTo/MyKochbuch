# MyKochbuch

MariaDB-gestütztes Kochbuch-Modul für **IP-Symcon** (basiert auf `IPSModuleStrict`) mit eigener HTML5-Visualisierung (`GetVisualizationTile()`), bidirektionalen UI-Events (`ReceiveUIEvent()`), Chefkoch-Import, Portionen-Umrechnung, dynamischen Kategorien und integriertem Video-Player.

## Inhaltsverzeichnis

1. [Funktionsumfang](#funktionsumfang)
2. [Voraussetzungen](#voraussetzungen)
3. [Verzeichnisstruktur](#verzeichnisstruktur)
4. [Installation](#installation)
5. [Konfiguration](#konfiguration)
6. [Datenbank & Indizes](#datenbank--indizes)
7. [PHP-Referenz](#php-referenz)
8. [WebHook & Visualisierung](#webhook--visualisierung)
9. [Statusmeldungen](#statusmeldungen)

## Funktionsumfang

- **Kachelansicht (HTML5):** Responsive Rezeptübersicht mit Suche, Kategorie-Chips (`Alle` + konfigurierte Kategorien) und Detail-Modal.
- **Portionen-Umrechnung:** Dynamische Skalierung von `ingredient_items` über `-`, `+` und `Standard`.
- **Kategorien:** Frei konfigurierbar in der Instanzkonfiguration (`Categories`), Weitergabe im JSON-Payload und Persistierung via `UISetCategory` -> `SetRecipeCategory()`.
- **Video-Player:** Umschaltbarer `Video`-Button im Modal (ersetzt das Bild durch `<video>` für lokale/Hook-Streams oder `<iframe>` für YouTube/Vimeo) inklusive sauberem Stoppen beim Schließen.
- **Chefkoch-Import:** Laden von Rezeptmetadaten via `cURL`/Stream-Fallback, Bereinigung von Titeln (`cleanRecipeTitle()`) und lokaler Bild-Cache.

## Voraussetzungen

- IP-Symcon mit Unterstützung für `IPSModuleStrict` (empfohlen ab IP-Symcon 8.1 / 9.x)
- MariaDB / MySQL-Server mit PHP-Erweiterung `mysqli` (Zeichensatz `utf8mb4`)
- Schreib-/Leserechte für das konfigurierte Bild-Cache-Verzeichnis

## Verzeichnisstruktur

```text
MyKochbuch/
├── library.json
├── README.md
└── Kochbuch/
    ├── module.json
    ├── form.json
    ├── module.php
    └── module.html
```

## Installation

1. Repository oder Ordner über **Module Control** in IP-Symcon einbinden (bzw. lokal im `modules`-Verzeichnis ablegen und den Dienst neu starten).
2. Im Objektbaum eine neue Instanz **MyKochbuch** anlegen.
3. Datenbank-Zugangsdaten und Verzeichnisse eintragen und **Übernehmen** klicken.

## Konfiguration

| Eigenschaft | Typ | Standard | Beschreibung |
| :--- | :--- | :--- | :--- |
| `DBHost` | string | `192.168.178.141` | Hostname oder IP der MariaDB-Instanz |
| `DBPort` | int | `3306` | TCP-Port der Datenbank |
| `DBName` | string | `mykochbuch` | Name der Datenbank |
| `DBUser` | string | `kochbuch` | Datenbankbenutzer |
| `DBPassword` | string | `""` | Passwort (in `form.json` als `PasswordTextBox` führen) |
| `Categories` | string | `Essen, Backen, Eis, Brot` | Kommagetrennte Kategorieliste (`Alle` wird reserviert) |
| `ChefkochURL` | string | `""` | Standard-URL für `ImportChefkoch()` |
| `OverwriteExisting` | bool | `false` | Bestehende Rezepte beim Import überschreiben |
| `ImageCacheDir` | string | `/var/lib/symcon/user/mykochbuch/images` | Lokales Verzeichnis für gecachte Bilder |
| `ImageBaseUrl` | string | `/hook/mykochbuch-img` | Basis-URL für die Auslieferung im Frontend |

## Datenbank & Indizes

Erwartete Tabellen: `recipes` (u. a. `id`, `external_key`, `title`, `source_type`, `category`, `source_url`, `servings_base`, `image_path`, `video_url`, `created_at`), `ingredients` und `steps`.

Empfohlene Indizes für `RefreshRecipes()`:

```sql
ALTER TABLE ingredients
  ADD INDEX idx_ingredients_recipe_sort (recipe_id, sort_order, id);

ALTER TABLE steps
  ADD INDEX idx_steps_recipe_sort (recipe_id, step_number, id);

ALTER TABLE recipes
  ADD INDEX idx_recipes_id_desc (id DESC);
```

## PHP-Referenz

- `MK_RefreshRecipes(int $InstanceID): string` – Lädt Rezepte, Zutaten und Schritte aus MariaDB, aktualisiert `RecipesCache` und pusht den Payload an die Visualisierung.
- `MK_ImportChefkoch(int $InstanceID, string $url = ''): bool` – Importiert ein Rezept (optional mit abweichender URL) und cached das Bild lokal.
- `MK_SetRecipeCategory(int $InstanceID, int $recipeId, string $category): bool` – Normalisiert und speichert die Kategorie eines Rezepts und aktualisiert den Cache.
- `MK_TestConnection(int $InstanceID): bool` – Prüft die `mysqli`-Verbindung inklusive `SELECT 1`.
- `MK_UIRequestData(int $InstanceID): void` – Sendet den aktuellen Cache-Stand an die Visualisierung.

## WebHook & Visualisierung

- **Hook-Endpunkt:** `/hook/mykochbuch-img` (`ProcessHookData()`) prüft Dateinamen und MIME-Typen (`image/jpeg`, `image/png`, `image/webp`, `image/gif`), bereinigt aktive Output-Buffer und streamt Dateien per `fpassthru()`.
- **UI-Events:** `ReceiveUIEvent(string $Ident, string $Data)` verarbeitet `UIRequestData` und `UISetCategory`.
- **Cache-Richtwerte:** Unkritisch bis ca. 500 KB, beobachten ab ca. 1–2 MB, Lazy-Loading erwägen ab ca. 2–5 MB.

## Statusmeldungen

| Status | Bedeutung |
| :--- | :--- |
| `102` | Aktiv – Datenbankverbindung und `RefreshRecipes()` erfolgreich |
| `201` | Fehler – Datenbankverbindung fehlgeschlagen (Details im Debug-Fenster) |