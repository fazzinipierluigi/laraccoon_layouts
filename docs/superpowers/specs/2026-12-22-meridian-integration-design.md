# laraccoon-layouts 1.1.0 — integrazione in app terze (Meridian)

Data: 2026-12-22 · Stato: bozza da approvare

## Intento

Il pacchetto deve poter essere integrato in Meridian (e app simili) che hanno:
un proprio gruppo di rotte con ACL (just-a-gate), più griglie Raccoon Tables
per pagina, la stessa tabella in più pagine, UI Tabler (modali, combobox,
dropdown), un permesso dedicato per pubblicare layout, traduzioni in `lang/`.

Esistono già altre installazioni della 1.0.x: **nessuna deve rompersi** con
`composer update` (`^1.0`).

## Obiettivi

1. Rotte registrabili dentro il gruppo dell'app (`register_routes => false` +
   `RaccoonLayouts::routes()`); controller con nome univoco.
2. API JavaScript per istanza (`RaccoonLayouts.attach(grid, {...})`), più griglie
   per pagina, nessuna funzione globale richiesta.
3. Chiave della tabella esplicita (`key` / `page_key`) scelta da chi integra.
4. UI sostituibile: callback per prompt/confirm/notify; vista dropdown
   pubblicabile; modalità solo-API senza markup.
5. Validazione di `layout_data` (struttura + dimensione) e nome unico per
   utente+chiave.
6. Gate configurabile per chi può rendere pubblico un layout.
7. Un solo default per utente+chiave, garantito nel codice (transazione) e,
   opzionalmente, nel DB (indice).
8. Traduzioni da `lang/` di Laravel.
9. Rilascio `1.1.0` (tag stabile).

## Non obiettivi

- Nessuna rimozione del comportamento 1.0.x: rimandata a una futura 2.0.0.
- Nessun cambio di tipo/lunghezza della colonna `page_key` (resta `VARCHAR(40)`).
- Nessun build step JS (niente npm/bundler): lo script resta inline nella
  direttiva `@raccoonLayoutsScripts`.
- Nessuna vista Tabler nel pacchetto: la scrive Meridian partendo dalla vista
  pubblicata.

## Anti-obiettivi (fallimento anche se "funziona")

- Un'installazione 1.0.x che dopo `composer update` cambia comportamento
  (rotte, chiavi, eventi, markup, testi) senza aver toccato nulla.
- Codice che richiede la nuova migrazione per funzionare.
- Closure nel file di config (rompono `config:cache`).

## Approcci considerati

- **A — release additiva 1.1.0 (scelto).** Nuovo modello affiancato al
  vecchio; default di config = comportamento attuale; parti vecchie marcate
  deprecated, rimosse in 2.0.0. Più codice, aggiornamento indolore.
- **B — ramo 1.x in manutenzione + 2.0.0 pulita.** Meno codice, ma due rami e
  riscrittura obbligatoria delle pagine per chi aggiorna. Scartato: esistono
  altre installazioni.

## Nota sul punto "tag stabile"

I tag `1.0.0`–`1.0.3` esistono già su origin. Se Meridian non li vede, il
problema è Packagist (pacchetto non registrato / webhook non attivo) o la
configurazione `repositories` di Meridian. Il lavoro qui si chiude col tag
`1.1.0`.

## Design

### 1. Rotte e controller

- Nuovo controller `Http\Controllers\DatagridLayoutController` con tutta la
  logica. `LayoutController` resta come sottoclasse vuota `@deprecated`
  (chi lo referenzia non si rompe); le rotte del pacchetto puntano a
  `DatagridLayoutController`.
- Nuova classe `Fazzinipierluigi\LaraccoonLayouts\RaccoonLayouts` con
  `public static function routes(array $options = []): void` che registra le
  rotte **senza middleware**, con prefisso URI `$options['prefix'] ??
  'raccoon-layouts'` e nomi `raccoon-layouts.*`:

  | Metodo | URI | Nome | Azione |
  |---|---|---|---|
  | GET | `page/{page_key}` | `raccoon-layouts.index` | `index` (ex getByPage) |
  | POST | `store` | `raccoon-layouts.store` | `store` |
  | PUT | `{id}` | `raccoon-layouts.update` | `update` |
  | DELETE | `{id}` | `raccoon-layouts.destroy` | `destroy` |
  | POST | `{id}/default` | `raccoon-layouts.default` | `setDefault` |
  | POST | `{id}/copy` | `raccoon-layouts.copy` | `copy` |

  URI identici a oggi. Il nome effettivo eredita il prefisso nome del gruppo
  dell'app (es. `meridian.raccoon-layouts.index`).
- Config `register_routes` (default `true`): se `true` il service provider
  chiama `RaccoonLayouts::routes()` dentro
  `Route::middleware(config middleware)->prefix(route_prefix)` come oggi.
  Se `false` non registra nulla e l'app chiama `RaccoonLayouts::routes()` nel
  proprio gruppo.
- Config `route_name_prefix` (default `'raccoon-layouts.'`): prefisso dei nomi
  usato lato server per generare gli URL passati al JS (`route()`); in Meridian
  sarà `'meridian.raccoon-layouts.'`. Se le rotte con quel nome non esistono,
  fallback all'URL costruito da `route_prefix` (comportamento attuale).
- Meridian: `Route::middleware(...acl...)->name('meridian.')->group(fn () =>
  RaccoonLayouts::routes())`. La chiave permessi deriva da
  `DatagridLayoutController`, univoca.

### 2. Chiave (page_key)

- Formato chiave esplicita: regex `^[A-Za-z0-9._:-]{1,40}$` (validata nel
  controller su `store` e su `index`). Esempi: `clienti.esposizioni`,
  `cliente:esposizioni`.
- Gli SHA1 esistenti rispettano la regex: nessuna migrazione dei dati.
- Se chi integra non passa una chiave, si usa la chiave calcolata come oggi
  (`page_key_strategy` url/route_name → sha1). Deprecated.

### 3. JavaScript

Script unico emesso da `@raccoonLayoutsScripts` (emissione idempotente: se già
presente nella pagina non si ridefinisce). Espone `window.RaccoonLayouts`:

```js
RaccoonLayouts.configure({ endpoints, ui, i18n, csrfToken }) // default globali
const inst = RaccoonLayouts.attach(grid, {
  key: 'clienti.esposizioni',        // obbligatoria per attach
  container: '#toolbar-esposizioni', // opzionale: elemento/selettore col markup della vista
  ui: { prompt, confirm, notify },   // opzionale: override per istanza
  autoloadDefault: true,             // applica il default dell'utente dopo il fetch
});
```

- `grid`: istanza `RaccoonGrid` (usa `grid.getLayout()` / `grid.setLayout()`).
  In alternativa un oggetto `{ getLayout, setLayout, resetLayout? }`.
- **Reset**: `attach` salva `grid.getLayout()` al momento dell'attach come
  layout iniziale; `inst.reset()` chiama `resetLayout` se fornito, altrimenti
  `setLayout(initial)`.
- Metodi istanza (tutti Promise): `refresh()`, `load(id)`, `reset()`,
  `save(id)`, `saveAs(name, isPublic?)`, `rename(id, name)`, `copy(id)`,
  `setDefault(id)`, `setPublic(id, bool)`, `delete(id)`; getter `layouts`, `selectedId`, `key`;
  `on(event, fn)` / `off(...)`; `detach()`.
- Metodi "interattivi" usati dalla vista, che passano dalla UI sostituibile:
  `promptSaveAs()`, `promptRename(id)`, `confirmDelete(id)`.
- Ogni azione riuscita emette un evento con lo stesso nome di oggi
  (`raccoon-layouts:loaded`, `saved`, `saved-as`, `renamed`, `copied`,
  `default-set`, `deleted`, più `visibility-changed`, `selected` e `error`):
  - via `inst.on(...)`;
  - come `CustomEvent` sul `container` (bubbles) se presente;
  - **non** su `document` (riservato all'istanza legacy).
  `detail = { instance, key, data }`.
- UI sostituibile, contratto (tutte possono restituire Promise):
  - `prompt({ title, label, value }) → string|null`
  - `confirm({ title, message, danger }) → boolean`
  - `notify({ type: 'error'|'success', message })`
  Default: `window.prompt/confirm/alert`. Meridian passa modali/avvisi Tabler
  via `RaccoonLayouts.configure({ ui })`.
- Errori: risposta 422 → messaggio dal primo errore di validazione Laravel;
  altri → messaggio tradotto generico. Sempre `notify({type:'error'})` +
  evento `error`; la Promise è rigettata.
- `layout.layout_data` applicato con `setLayout` solo su `load`.
- Pulsanti/voci non pertinenti: `save`, `rename`, `delete`, `setDefault`,
  `toggle-public` disabilitati se il layout selezionato non è dell'utente corrente
  (`user_id !== currentUserId`); `copy` sempre ammesso su layout visibili.
  Il server resta l'autorità.
- Il payload di `index` include per ogni layout `is_owner` (bool) e la
  risposta include `can_publish` (bool) a livello di elenco. Formato:
  **invariato per le richieste legacy** (array nudo) — la nuova forma
  `{ data: [...], meta: { can_publish } }` è restituita solo se la richiesta
  ha l'header `X-Raccoon-Layouts: 2`. Tutte le richieste delle istanze
  `attach` mandano questo header (vedi §6: attiva anche la validazione stretta).

### 4. Istanza legacy (deprecated)

- Se la pagina usa `@raccoonLayoutsScripts` e non chiama `attach`, il
  comportamento 1.0.x resta identico: `window.RaccoonLayouts.load/save/
  saveAs/rename/delete/setDefault/copy/t/setLocale/_layouts` operano su
  un'istanza di default che usa le globali `getLayout/setLayout/resetLayout`,
  la chiave calcolata (o `window.RaccoonLayoutsConfig.pageKey`) e
  `RaccoonLayoutsConfig.routes`, ed emette gli eventi su `document` con il
  `detail` di oggi.
- L'istanza di default si inizializza (fetch) solo se nella pagina c'è il
  markup legacy (`@raccoonLayoutsDropdown` senza `key`) **oppure** esiste una
  globale `getLayout`; così una pagina solo-`attach` non fa fetch inutili.
- Primo uso di un metodo legacy → un solo `console.warn` di deprecazione.

### 5. Vista dropdown

- `@raccoonLayoutsDropdown([...])`:
  - senza `key` → markup legacy invariato (id fissi, classi BEM), legato
    all'istanza legacy. Deprecated.
  - con `key` → nuova vista `raccoon-layouts::dropdown` senza id, con hook
    `data-rl="select|menu-trigger|menu|item-save|item-save-as|item-rename|
    item-copy|item-set-default|item-toggle-public|item-delete"` e attributo
    `data-raccoon-layouts-key` sul wrapper; classi BEM mantenute per lo stile.
    Parametri: `key` (obbligatorio), `class`, `grid` (opzionale: nome di
    variabile globale JS della griglia → auto-attach a DOMContentLoaded),
    `id` (opzionale, id del wrapper).
  - senza `grid`, chi integra chiama
    `RaccoonLayouts.attach(grid, { key, container: '[data-raccoon-layouts-key="..."]' })`.
- La logica del controllo (riempire la select, abilitare voci, collegare le
  azioni) sta nel JS dell'istanza e lavora **solo tramite gli hook `data-rl`**,
  non tramite tag specifici: una vista Tabler che usa gli stessi hook (anche
  su `<a class="dropdown-item">` o su una combobox basata su `<select>`)
  funziona senza riscrivere JS.
  Per combobox non basate su `<select>` si usa la modalità solo-API: niente
  `container`, eventi + metodi.
- Pubblicazione: tag `raccoon-layouts-views` → `resources/views/vendor/
  raccoon-layouts/`. **Viene pubblicata solo la nuova vista** (`dropdown.blade.php`);
  il markup legacy vive in `legacy/dropdown.blade.php`, non pubblicato
  (evita il drift corretto nel commit 94d9fcb).

### 6. Validazione

- **Ambito (scelta utente):** le regole di questa sezione (struttura, dimensione,
  scarto chiavi ignote, nome unico, regex chiave §2) si applicano **solo** alle
  richieste con header `X-Raccoon-Layouts: 2` (istanze `attach`). Le richieste
  legacy mantengono esattamente le regole 1.0.x (`layout_data` array qualsiasi,
  `page_key` string max 40, nomi duplicati ammessi). Il controllo transazionale
  del default (§8) e il publish gate (§7) valgono per tutti: con config di
  default non cambiano il comportamento.
- `layout_data` (store e update), regole Laravel:
  - `columns`: required, array, max 500 elementi; ogni elemento:
    `id` required string max 191; `hidden` boolean; `width` numeric 0–10000;
    `pinned` nullable in `left,right`.
  - `sort`: nullable array max 50; `columnId` required string; `dir` required
    in `ASC,DESC`.
  - `filters`: nullable array max 100; `columnId` required string; `sign`
    required in elenco FilterSign di raccoon-tables (`= != == !== > < >= <= a_
    _a regex empty !empty + - in T F`); `value` libero (scalare/array/null).
  - `pagination`: nullable array; `page` integer ≥1; `pageSize` integer 1–10000.
  - `rowGroups`: nullable array max 50 di string.
  - Chiavi top-level non elencate: **scartate** (si salva solo il validato).
  - Dimensione: JSON del `layout_data` ≤ `config('raccoon_layouts.max_layout_bytes')`
    (default 65536) → 422.
- `name`: required string max 255, trim, unico per (`user_id`, `page_key`) —
  regola `Rule::unique` con scope; su update esclude sé stesso.
- `copy`: il nome "Copia di X" diventa unico aggiungendo ` (2)`, ` (3)`, …
  Prefisso tradotto (oggi è hardcoded italiano).
- Logica in una FormRequest (`StoreLayoutRequest`, `UpdateLayoutRequest`) +
  una classe `LayoutDataRules` riusabile.

### 7. Permesso di pubblicazione

- Config `publish_gate` (default `null`). `null` = tutti possono pubblicare
  (comportamento attuale). Stringa = nome di un Gate/ability: `Gate::allows($name)`.
- Applicato **solo al passaggio a pubblico**: `store` con `is_public=true`, o
  `update` che porta `is_public` da false a true → 403 se negato. *(Scelta
  assistente.)* Il proprietario di un layout già pubblico (pubblicato prima del
  gate o con permesso poi revocato) può sempre modificarlo, rinominarlo,
  renderlo privato o eliminarlo. Su `copy` la copia è sempre privata (come oggi).
- UI (scelta utente): metodo JS `setPublic(id, bool)` (PUT `{id}` con
  `is_public`) + voce di menu `data-rl="item-toggle-public"` nella vista nuova,
  con testo "Rendi pubblico"/"Rendi privato" in base allo stato; la voce è
  nascosta se `meta.can_publish` è false **e** il layout selezionato è privato
  (se è pubblico resta visibile per poterlo rendere privato).
- `index` (v2) espone `meta.can_publish`.

### 8. Default unico ed eliminazione

- `setDefault`: `DB::transaction` + `lockForUpdate` sulle righe
  (`user_id`, `page_key`), azzera gli altri, imposta questo. Funziona senza
  nuova migrazione.
- Nuovo endpoint non necessario per "togliere il default": `setDefault` su un
  layout già default lo toglie? **No** — resta idempotente. Toggle fuori scope.
- Migrazione **opzionale** `2024_06_01_000000_add_unique_indexes_to_datagrid_layouts`
  (pubblicata con lo stesso tag `raccoon-layouts-migrations`):
  1. dedup nomi: per ogni gruppo (`user_id`, `page_key`, `name`) duplicato,
     rinomina i successivi in `name (2)`, `name (3)` …;
  2. dedup default: per ogni (`user_id`, `page_key`) con più `is_default`,
     tiene il più recente (`updated_at`, poi `id`);
  3. `unique(user_id, page_key, name)`;
  4. colonna generata `default_marker` (`CASE WHEN is_default THEN 1 END`,
     nullable) + `unique(user_id, page_key, default_marker)` — portabile su
     MySQL 5.7+/MariaDB/PostgreSQL/SQLite (i NULL non collidono). Se il driver
     non supporta colonne generate, il passo 4 si salta.
  `down()` rimuove indici e colonna.
- Eliminazione: solo il proprietario può eliminare/modificare/rinominare/
  impostare default, anche su layout pubblici (già così: query con
  `user_id = auth()->id()` → 404 per gli altri). Va **documentato** nel README.

### 9. Traduzioni

- File `lang/{en,it,es,fr,de}/raccoon-layouts.php` (chiavi = quelle di
  `_i18n` attuale + nuove: `copyPrefix`, `errValidation`, `errForbidden`,
  `titleSaveAs`, `titleRename`, `titleDelete`, `makePublic`, `makePrivate`).
- `loadTranslationsFrom(..., 'raccoon-layouts')` + publish tag
  `raccoon-layouts-lang` → `lang/vendor/raccoon-layouts`.
- Lo script prende i testi da `__('raccoon-layouts::raccoon-layouts')` per
  `app()->getLocale()` e li serializza in JS.
- Compat *(scelta assistente)*: il default di `locale` nel config del pacchetto
  **resta `'en'`**, così le installazioni esistenti vedono gli stessi testi.
  Valore `null` = usa `app()->getLocale()` (Meridian imposta `null`). I testi
  arrivano comunque da `lang/` in ogni caso.
  `RaccoonLayoutsConfig.i18n` / `configure({i18n})` continuano a sovrascrivere.
  `setLocale` legacy continua a funzionare sui dizionari serializzati
  (serializziamo tutte e 5 le lingue solo per l'istanza legacy).

### 10. Config finale

```php
return [
    'register_routes'   => true,
    'route_prefix'      => 'raccoon-layouts',
    'route_name_prefix' => 'raccoon-layouts.',
    'middleware'        => ['web', 'auth'],
    'user_model'        => App\Models\User::class,
    'page_key_strategy' => 'url',   // deprecated: solo per chiave implicita
    'locale'            => 'en',    // null = app()->getLocale()
    'publish_gate'      => null,    // null = tutti; stringa = ability Gate
    'max_layout_bytes'  => 65536,
];
```

### 11. Test

- Aggiungere `orchestra/testbench` + `phpunit` in `require-dev` (matrice
  Laravel 9–13 lasciata alla CI se presente; localmente versione corrente).
- Feature test PHP: registrazione rotte (auto / `register_routes=false` +
  `routes()` in gruppo con prefisso nome), CRUD con proprietà, validazione
  struttura/dimensione/nome unico/chiave, publish gate, setDefault unico,
  copy con nome unico, v1 vs v2 di `index`, migrazione opzionale con dati
  duplicati (SQLite).
- JS: nessuna infrastruttura di test oggi. Verifica manuale con pagina demo
  (due griglie + istanza legacy) in `demo/` non distribuita (`.gitattributes
  export-ignore`).

### 12. Documentazione e rilascio

- README: nuova sezione "Integrazione (consigliata)" con `attach`, `key`,
  `routes()`, UI callbacks, vista pubblicabile, publish gate, migrazione
  opzionale, regola "solo il proprietario elimina"; sezione "Legacy
  (deprecated)" con l'uso 1.0.x; esempio Meridian.
- `CHANGELOG.md` nuovo.
- Tag `1.1.0` dopo merge (push del tag: confermato dall'utente al momento).

## Lasciato al builder

- Struttura interna del JS (classe/closure), purché ES5-compatibile come oggi
  o ES2017 se più semplice (nessun transpiling).
- Nomi delle classi FormRequest e helper.
- Dettaglio del dedup nella migrazione (query vs chunk in PHP).
