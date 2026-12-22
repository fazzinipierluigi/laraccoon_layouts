# laraccoon-layouts 1.1.0 (integrazione Meridian) Implementation Plan

> **For agentic workers:** REQUIRED SUB-SKILL: Use superpowers:subagent-driven-development (recommended) or superpowers:executing-plans to implement this plan task-by-task. Steps use checkbox (`- [ ]`) syntax for tracking.

**Goal:** Rendere il pacchetto integrabile in app con gruppi di rotte/ACL propri, più griglie per pagina, UI sostituibile, validazione e permesso di pubblicazione, senza cambiare il comportamento delle installazioni 1.0.x.

**Architecture:** Due percorsi affiancati. *Legacy* (richieste senza header `X-Raccoon-Layouts: 2`, `window.RaccoonLayouts.*`, dropdown senza `key`): comportamento 1.0.x invariato. *v2* (istanze `RaccoonLayouts.attach`, header `X-Raccoon-Layouts: 2`, dropdown con `key`): chiave esplicita, validazione stretta, payload `{data, meta}`. Lato PHP la classe `RaccoonLayouts` concentra routes/endpoints/locale/canPublish/isV2; il controller `DatagridLayoutController` sostituisce `LayoutController`.

**Tech Stack:** PHP 8.0+, Laravel 9–13, Orchestra Testbench + PHPUnit (dev), JS vanilla inline (nessun build), raccoon-tables IIFE per la demo.

**Spec:** `docs/superpowers/specs/2026-12-22-meridian-integration-design.md`

## Global Constraints

- Nessun cambiamento osservabile per richieste/pagine legacy con config di default (rotte, URI, payload array nudo, regole di validazione 1.0.x, eventi su `document` con `detail` attuale, markup con id fissi, testi inglesi, nome copia `"Copia di " . name`).
- Nessuna closure nel config. Nessun cambio a tipo/lunghezza di `page_key` (`VARCHAR(40)`).
- Il codice non deve richiedere la migrazione opzionale per funzionare.
- Header v2: `X-Raccoon-Layouts: 2` (esatto).
- Regex chiave v2: `^[A-Za-z0-9._:-]{1,40}$`.
- Config finale (valori esatti): `register_routes => true`, `route_prefix => 'raccoon-layouts'`, `route_name_prefix => 'raccoon-layouts.'`, `middleware => ['web','auth']`, `user_model => App\Models\User::class`, `page_key_strategy => 'url'`, `locale => 'en'` (null = `app()->getLocale()`), `publish_gate => null`, `max_layout_bytes => 65536`.
- JS senza transpiling, compatibile con i browser evergreen (ES2017 ammesso).
- Commit: **mai** trailer `Co-Authored-By`.
- Test PHP: `php -d extension=pdo_sqlite vendor/bin/phpunit` (pdo_sqlite non è abilitato di default nel PHP locale). Aggiungere script composer `test` con lo stesso comando.

## Review Focus

1. Pagina con griglia legacy **e** istanza `attach` insieme: gli eventi delle istanze nuove (sul container, bubbles) non devono far ricostruire la select legacy → guard `e.target === document` nei listener della vista legacy; test di render in Task 9, verifica in demo Task 10.
2. Due `@raccoonLayoutsScripts` nella stessa pagina: lo script non deve ridefinire `window.RaccoonLayouts` né rifare il fetch legacy → guard idempotente; test di render in Task 8.
3. Migrazione opzionale su dati con nomi duplicati e più default per lo stesso utente+chiave: non deve fallire → test in Task 7.
4. Utente senza permesso con layout già pubblico: può rinominarlo/renderlo privato/eliminarlo; non può pubblicarne uno privato → test in Task 4.
5. Rotte registrate in un gruppo con prefisso nome (`meridian.`) e prefisso URI diverso: gli URL passati al JS devono puntare alle rotte reali → test in Task 2.

---

### Task 1: Infrastruttura test + test di caratterizzazione 1.0.x

**Files:**
- Modify: `composer.json` (require-dev, autoload-dev, scripts)
- Create: `phpunit.xml.dist`, `tests/TestCase.php`, `tests/Feature/LegacyBehaviourTest.php`, `.gitattributes`
- Modify: `.gitignore` (crearlo se assente: `/vendor`, `composer.lock`, `.phpunit.cache`, `.phpunit.result.cache`)

**Interfaces:**
- Produces: `Tests\TestCase` (namespace `Fazzinipierluigi\LaraccoonLayouts\Tests`) con: provider registrato, DB sqlite `:memory:`, tabella `users` (migrazioni Laravel di testbench), migrazione pacchetto caricata da `database/migrations`, `config('raccoon_layouts.user_model')` = `Illuminate\Foundation\Auth\User`; helper `protected function user(): Authenticatable` (crea un utente) e `protected function v2(): array` → `['X-Raccoon-Layouts' => '2', 'Accept' => 'application/json']`. CSRF: test usano `withoutMiddleware(VerifyCsrfToken::class)` dove serve, o middleware config `['web','auth']` con `actingAs`.

- [x] **Step 1:** `composer.json` require-dev: `"orchestra/testbench": "^7.0|^8.0|^9.0|^10.0|^11.0"`, `"phpunit/phpunit": "^9.5|^10.0|^11.0|^12.0"`; autoload-dev `Fazzinipierluigi\\LaraccoonLayouts\\Tests\\` → `tests/`; script `"test": "php -d extension=pdo_sqlite vendor/bin/phpunit"`. `.gitattributes`: `/tests export-ignore`, `/demo export-ignore`, `/docs export-ignore`, `phpunit.xml.dist export-ignore`. Run `composer install`.
- [x] **Step 2:** Scrivere `LegacyBehaviourTest` sul codice **attuale** (caratterizzazione, deve passare subito):
  - `test_index_returns_own_and_public_layouts_as_bare_array` — 1 proprio, 1 pubblico altrui, 1 privato altrui → GET `/raccoon-layouts/page/{key}` → 200, JSON è lista di 2 elementi con chiavi `id,user_id,name,layout_data,is_public,is_default`.
  - `test_store_accepts_any_array_and_duplicate_names` — POST `/raccoon-layouts/store` due volte con stesso nome, `layout_data` `{"foo":1}`, `page_key` `"a b/c"` → 201 entrambe, `layout_data` salvato `{"foo":1}`.
  - `test_only_owner_can_update_delete_set_default` — altro utente su layout pubblico → 404 su PUT, DELETE, POST default.
  - `test_copy_uses_italian_prefix` — POST `/{id}/copy` → 201, `name === 'Copia di X'`, `is_public === false`.
  - `test_set_default_unsets_others` — due layout, default sul secondo → solo il secondo `is_default`.
- [x] **Step 3:** `composer test` → PASS (5 test).
- [x] **Step 4:** Commit `test: infrastruttura testbench e test di caratterizzazione 1.0.x`.

### Task 2: Classe RaccoonLayouts, rotte e controller rinominato

**Files:**
- Create: `src/RaccoonLayouts.php`, `src/Http/Controllers/DatagridLayoutController.php`, `tests/Feature/RoutesTest.php`
- Modify: `src/Http/Controllers/LayoutController.php` (→ `class LayoutController extends DatagridLayoutController {}` con `@deprecated`), `src/RaccoonLayoutsServiceProvider.php`, `config/raccoon_layouts.php` (tutte le chiavi della config finale)
- Delete: `routes/api.php`

**Interfaces:**
- Produces:
  - `RaccoonLayouts::routes(array $options = []): void` — registra le 6 rotte (tabella spec §1) con prefisso URI `$options['prefix'] ?? 'raccoon-layouts'`, nomi `raccoon-layouts.{index,store,update,destroy,default,copy}`, vincolo `{id}` numerico, nessun middleware.
  - `RaccoonLayouts::endpoints(): array` → `['index' => '…/page/__KEY__', 'store' => '…/store', 'update' => '…/__ID__', 'destroy' => '…/__ID__', 'default' => '…/__ID__/default', 'copy' => '…/__ID__/copy']` (URL relativi alla root, senza host). Usa `route(config route_name_prefix . name, params, false)` se `Route::has(...)`, altrimenti `'/' . trim(config route_prefix, '/') . '/…'`.
  - `RaccoonLayouts::isV2(Request $request): bool` — `$request->header('X-Raccoon-Layouts') === '2'`.
  - Metodi controller: `index(Request, string $page_key)`, `store`, `update(Request, int $id)`, `destroy(int $id)`, `setDefault(int $id)`, `copy(Request, int $id)` — corpo spostato da `LayoutController` invariato in questo task.
  - Provider: se `config('raccoon_layouts.register_routes')` → `Route::middleware(config middleware)->prefix(config route_prefix)->group(fn () => RaccoonLayouts::routes(['prefix' => '']))`.

- [x] **Step 1:** Test in `RoutesTest`:
  - `test_routes_auto_registered_with_names` — `Route::has('raccoon-layouts.index')` true; `route('raccoon-layouts.copy', ['id' => 5], false) === '/raccoon-layouts/5/copy'`; action usa `DatagridLayoutController`.
  - `test_register_routes_false_registers_nothing` — in `defineEnvironment` config `register_routes=false` → `Route::has('raccoon-layouts.index')` false.
  - `test_routes_inside_app_group` — `register_routes=false`, poi `Route::middleware(['web','auth'])->prefix('meridian')->name('meridian.')->group(fn () => RaccoonLayouts::routes())`; config `route_name_prefix='meridian.raccoon-layouts.'`; refresh name lookups → `RaccoonLayouts::endpoints()['index'] === '/meridian/raccoon-layouts/page/__KEY__'`, `['default'] === '/meridian/raccoon-layouts/__ID__/default'`; GET autenticata su `/meridian/raccoon-layouts/page/k` → 200.
  - `test_endpoints_fallback_without_named_routes` — `register_routes=false`, nessuna rotta → `endpoints()['store'] === '/raccoon-layouts/store'`.
  - `test_legacy_layout_controller_class_still_exists` — `is_subclass_of(LayoutController::class, DatagridLayoutController::class)`.
- [x] **Step 2:** Run → FAIL (classe `RaccoonLayouts` assente).
- [x] **Step 3:** Implementare secondo Interfaces.
- [x] **Step 4:** `composer test` → PASS, incluso `LegacyBehaviourTest`.
- [x] **Step 5:** Commit `feat: RaccoonLayouts::routes(), register_routes e DatagridLayoutController`.

### Task 3: Validazione stretta v2, is_owner e payload v2

**Files:**
- Create: `src/Validation/LayoutDataRules.php`, `src/Http/Requests/StoreLayoutRequest.php`, `src/Http/Requests/UpdateLayoutRequest.php`, `tests/Feature/V2ValidationTest.php`
- Modify: `src/Http/Controllers/DatagridLayoutController.php`, `src/Models/DatagridLayout.php`

**Interfaces:**
- Produces:
  - `LayoutDataRules::rules(string $prefix = 'layout_data'): array` — regole spec §6 (columns max 500; `id` string max 191; `hidden` boolean; `width` numeric 0–10000; `pinned` nullable in `left,right`; `sort` max 50, `dir` in `ASC,DESC`; `filters` max 100, `sign` in `= != == !== > < >= <= a_ _a regex empty !empty + - in T F`; `pagination.page` integer min 1, `pagination.pageSize` integer 1–10000; `rowGroups` max 50 string) + regola closure di dimensione su `layout_data`: `strlen(json_encode($value)) > config('raccoon_layouts.max_layout_bytes')` → fallisce.
  - `LayoutDataRules::sanitize(array $data): array` — tiene solo top-level `columns,sort,filters,pagination,rowGroups`; per elemento `columns` solo `id,hidden,width,pinned`; `sort` solo `columnId,dir`; `filters` solo `columnId,value,sign`; `pagination` solo `page,pageSize`. Chiavi assenti restano assenti.
  - `LayoutDataRules::KEY_REGEX = '/^[A-Za-z0-9._:-]{1,40}$/'`.
  - FormRequest: `authorize()` true; `rules()` legacy = regole 1.0.x esatte (store: `name required|string|max:255`, `page_key required|string|max:40`, `layout_data required|array`, `is_public boolean`; update: `sometimes` come oggi); v2 = `name` required string max 255 + `Rule::unique('datagrid_layouts','name')->where(user_id, page_key)` (update: `->ignore($id)` e page_key del layout, `name` sometimes), `page_key` required regex `KEY_REGEX`, `layout_data` required array + `LayoutDataRules::rules()` (update: `sometimes`), `is_public` boolean. `prepareForValidation` in v2: trim `name`.
  - Model: `$appends = ['is_owner']`, accessor `is_owner` = `(int) $this->user_id === (int) auth()->id()`.
  - `index` v2: page_key non conforme alla regex → 422; risposta `{"data": [...], "meta": {"can_publish": true}}` (`can_publish` = `true` fisso in questo task, sostituito in Task 4). Legacy: array nudo (ora con `is_owner` in più).
  - store/update v2: salva `LayoutDataRules::sanitize($validated['layout_data'])`.

- [x] **Step 1:** Test in `V2ValidationTest` (tutti con header `v2()` salvo indicazione):
  - `test_store_rejects_bad_structure` — `layout_data` `{"columns":[{"hidden":true}]}` → 422 con errore su `layout_data.columns.0.id`; `sort` con `dir:"up"` → 422.
  - `test_store_rejects_oversized_layout` — config `max_layout_bytes=100`, colonne che superano 100 byte → 422 errore su `layout_data`.
  - `test_store_discards_unknown_keys` — `{"columns":[{"id":"a","x":1}],"evil":1}` → 201, salvato `{"columns":[{"id":"a"}]}`.
  - `test_name_unique_per_user_and_key` — stesso nome stessa chiave → 422 su `name`; stesso nome altra chiave → 201; stesso nome altro utente → 201; update rinominando a sé stesso → 200.
  - `test_key_regex` — `page_key` `"a b"` → 422; `"clienti.esposizioni"` → 201; GET index v2 su `/page/a%20b` → 422.
  - `test_index_v2_shape` — `{data:[{…,"is_owner":true}], meta:{can_publish:true}}`.
  - `test_legacy_requests_unchanged` — senza header: duplicati e `{"foo":1}` → 201 (riusa i casi di Task 1, che devono continuare a passare).
- [x] **Step 2:** Run → FAIL.
- [x] **Step 3:** Implementare.
- [x] **Step 4:** `composer test` → PASS.
- [x] **Step 5:** Commit `feat: validazione stretta per richieste v2 e payload index v2`.

### Task 4: Publish gate e setPublic lato server

**Files:**
- Modify: `src/RaccoonLayouts.php`, `src/Http/Controllers/DatagridLayoutController.php`
- Create: `tests/Feature/PublishGateTest.php`

**Interfaces:**
- Produces: `RaccoonLayouts::canPublish(): bool` — `config('raccoon_layouts.publish_gate')` null → true; altrimenti `Gate::allows($ability)`. `meta.can_publish` usa questo valore.
- Regola: 403 solo se `store` con `is_public=true`, o `update` con `is_public=true` su layout attualmente privato, e `canPublish()` è false. Vale per legacy e v2 (con config default nessun effetto).

- [x] **Step 1:** Test (`Gate::define('publish-layouts', fn ($u) => $u->id === $this->allowedId)`, config `publish_gate='publish-layouts'`):
  - `test_store_public_forbidden_without_permission` → 403; privato → 201.
  - `test_update_private_to_public_forbidden` → 403; con permesso → 200.
  - `test_owner_without_permission_can_manage_already_public_layout` — layout già `is_public=true`: PUT `name` → 200, PUT `layout_data` → 200, PUT `is_public=false` → 200, DELETE → 200.
  - `test_null_gate_allows_everyone` — config null → store pubblico 201.
  - `test_index_meta_can_publish` — senza permesso `meta.can_publish === false`.
- [x] **Step 2:** Run → FAIL. **Step 3:** Implementare. **Step 4:** `composer test` → PASS.
- [x] **Step 5:** Commit `feat: publish_gate per la pubblicazione dei layout`.

### Task 5: Traduzioni da lang/ e risoluzione della lingua

**Files:**
- Create: `lang/{en,it,es,fr,de}/raccoon-layouts.php`, `tests/Feature/TranslationsTest.php`
- Modify: `src/RaccoonLayoutsServiceProvider.php`, `src/RaccoonLayouts.php`

**Interfaces:**
- File lang: chiavi e testi = dizionari `_i18n` attuali in `resources/views/scripts.blade.php` (copiare esattamente), più: `titleSaveAs`, `titleRename`, `titleDelete`, `makePublic`, `makePrivate`, `errValidation`, `errForbidden`. `copyPrefix` già presente (`'Copy of '`, `'Copia di '`, …).
- Provider: `loadTranslationsFrom(__DIR__.'/../lang', 'raccoon-layouts')`; publish tag `raccoon-layouts-lang` → `lang_path('vendor/raccoon-layouts')`.
- `RaccoonLayouts::locale(): string` — `config('raccoon_layouts.locale') ?? app()->getLocale()`; se `trans('raccoon-layouts::raccoon-layouts', [], $l)` non è array → `'en'`.
- `RaccoonLayouts::messages(?string $locale = null): array` — array del file lang della lingua.
- `RaccoonLayouts::allMessages(): array` — `['en'=>…,'it'=>…,'es'=>…,'fr'=>…,'de'=>…]` (per l'istanza legacy).

- [x] **Step 1:** Test: `test_default_locale_is_en` (app locale `it`, config default → `locale() === 'en'`); `test_null_locale_uses_app_locale` (`null` + app `it` → `'it'`, `messages()['save'] === 'Salva'`); `test_unknown_locale_falls_back_to_en` (`null` + app `pt` → `'en'`); `test_all_locales_have_same_keys` (stesse chiavi in tutte e 5).
- [x] **Step 2:** FAIL. **Step 3:** Implementare. **Step 4:** PASS.
- [x] **Step 5:** Commit `feat: traduzioni da lang/ con lingua configurabile`.

### Task 6: Default unico transazionale e copia con nome unico (v2)

**Files:**
- Modify: `src/Http/Controllers/DatagridLayoutController.php`, `src/Models/DatagridLayout.php`
- Create: `tests/Feature/DefaultAndCopyTest.php`

**Interfaces:**
- Produces: `DatagridLayout::uniqueName(int $userId, string $pageKey, string $base): string` — `$base` se libero, altrimenti `"$base (2)"`, `"$base (3)"`, … .
- `setDefault`: `DB::transaction` → `lockForUpdate()` sulle righe (`user_id`, `page_key`) → azzera altri → imposta questo. Risposta invariata.
- `copy`: legacy → nome `'Copia di ' . $name` invariato; v2 → `uniqueName(auth id, page_key, RaccoonLayouts::messages()['copyPrefix'] . $name)`.

- [x] **Step 1:** Test: `test_set_default_leaves_single_default` (3 layout, default su ciascuno in sequenza → sempre esattamente 1 `is_default` per utente+chiave; layout di un'altra chiave non toccati); `test_v2_copy_generates_unique_names` (locale `it` via config: due copie di "X" → `"Copia di X"`, `"Copia di X (2)"`); `test_v2_copy_english_default` (config default → `"Copy of X"`); `test_legacy_copy_unchanged` (già in Task 1).
- [x] **Step 2:** FAIL. **Step 3:** Implementare. **Step 4:** PASS.
- [x] **Step 5:** Commit `feat: default unico transazionale e copia con nome univoco`.

### Task 7: Migrazione opzionale indici unici

**Files:**
- Create: `database/migrations/2024_06_01_000000_add_unique_indexes_to_datagrid_layouts.php`, `tests/Feature/UniqueIndexesMigrationTest.php`

**Interfaces:**
- `up()`: (1) dedup nomi per (`user_id`,`page_key`,`name`) ordinati per `id`: i successivi diventano `name (2)`, `(3)`… saltando nomi già occupati; (2) dedup default per (`user_id`,`page_key`): resta `is_default` il più recente per `updated_at` poi `id`; (3) `unique(['user_id','page_key','name'], 'datagrid_layouts_user_key_name_unique')`; (4) colonna `default_marker` nullable tinyint generata da `CASE WHEN is_default THEN 1 ELSE NULL END` — `virtualAs` su mysql/mariadb/sqlite, `storedAs` su pgsql, saltata su altri driver — + `unique(['user_id','page_key','default_marker'], 'datagrid_layouts_user_key_default_unique')`.
- `down()`: rimuove indici e colonna se presenti.
- Il TestCase **non** carica questa migrazione di default; il test la esegue esplicitamente (`$this->artisan('migrate', ['--path' => …, '--realpath' => true])` o `require` + `->up()`).

- [x] **Step 1:** Test: `test_migration_dedups_and_adds_indexes` — seed: 3 layout stesso utente/chiave nome "A", uno già "A (2)"; 2 default stessa chiave → dopo `up()`: nomi `A`, `A (2)`, `A (3)`, `A (4)`; 1 solo default (il più recente); insert diretto di un duplicato nome → `QueryException`; insert secondo default → `QueryException`; due righe non default stessa chiave → ok. `test_migration_down` → indici rimossi, insert duplicato ok.
- [x] **Step 2:** FAIL. **Step 3:** Implementare. **Step 4:** PASS (sqlite).
- [x] **Step 5:** Commit `feat: migrazione opzionale con indici unici per nome e default`.

### Task 8: JavaScript — API per istanza + istanza legacy

**Files:**
- Modify: `resources/views/scripts.blade.php` (riscrittura)
- Create: `tests/Feature/ScriptsViewTest.php`, `tests/js/check-scripts.mjs`

**Interfaces:**
- Consumes: `RaccoonLayouts::endpoints()`, `::locale()`, `::messages()`, `::allMessages()`, `::canPublish()`; chiave legacy calcolata come oggi (`page_key_strategy`), `serverDefaultLayout` come oggi.
- Produces (`window.RaccoonLayouts`):
  - guard: se `window.RaccoonLayouts && window.RaccoonLayouts.__v2` esiste, lo script esce subito.
  - `__v2: true`, `configure({ endpoints?, ui?, i18n?, csrfToken? }): void` (merge nei default globali).
  - `attach(grid, { key, container?, ui?, autoloadDefault = true }): Instance` — `key` obbligatoria (throw `Error` se assente o non conforme a `^[A-Za-z0-9._:-]{1,40}$`). `grid` = oggetto con `getLayout()`/`setLayout(l)` e opzionale `resetLayout()`. Salva `initial = grid.getLayout()`. Avvia `refresh()`. Se `container` (Element o selettore) → `bindView(instance, el)` (Task 9; in questo task stub che non fa nulla se la funzione non esiste ancora).
  - `Instance`: `key`, `layouts` (array), `selectedId` (string|null), `canPublish` (bool, da meta); metodi Promise `refresh()`, `load(id)`, `reset()`, `save(id)`, `saveAs(name, isPublic=false)`, `rename(id, name)`, `copy(id)`, `setDefault(id)`, `setPublic(id, bool)`, `delete(id)`; interattivi `promptSaveAs()`, `promptRename(id)`, `confirmDelete(id)`, `togglePublic(id)`; `on(name, fn)`, `off(name, fn)`, `detach()`, `t(key)`.
  - Tutte le fetch dell'istanza: header `X-Raccoon-Layouts: 2`, `X-CSRF-TOKEN`, JSON, `credentials: 'same-origin'`; URL da endpoints con `__KEY__` (encodeURIComponent) / `__ID__`.
  - `refresh` → `layouts = res.data`, `canPublish = res.meta.can_publish`; se primo refresh e `autoloadDefault` e c'è `is_default && is_owner` → `load(id)`.
  - `load(id)` → `setLayout(layout.layout_data)`, `selectedId = id`, evento `selected`; `reset()` → `resetLayout()` se esiste, altrimenti `setLayout(initial)`; `selectedId = null`, evento `selected` con `data: null`.
  - Eventi (nomi senza prefisso in `on`, con prefisso `raccoon-layouts:` come CustomEvent): `loaded`, `selected`, `saved`, `saved-as`, `renamed`, `copied`, `default-set`, `visibility-changed`, `deleted`, `error`. `detail = { instance, key, data }`. Dispatch: callback `on` + `CustomEvent(bubbles: true)` sul container se presente. **Mai** su `document` direttamente.
  - UI: `ui.prompt({title,label,value})`, `ui.confirm({title,message,danger})`, `ui.notify({type,message})`, ognuna può restituire valore o Promise. Default: `window.prompt(label, value||'')`, `window.confirm(message)`, `window.alert(message)` solo per `type:'error'`. Priorità: `attach` opts > `configure` > default.
  - Errori fetch: 422 → messaggio = primo valore di `errors`; 403 → `t('errForbidden')`; altro → `t('err…' specifico dell'azione)`. Sempre `notify({type:'error'})` + evento `error` + Promise rigettata.
  - Testi istanze: `messages(locale())` serializzati, sovrascrivibili da `configure({i18n})` (oggetto piatto chiave→testo).
  - **Legacy**: proprietà e metodi 1.0.x su `window.RaccoonLayouts` (`_layouts`, `_pageKey`, `_locale`, `_i18n` = `allMessages()` merge `RaccoonLayoutsConfig.i18n`, `_serverDefaultLayout`, `t`, `setLocale`, `load`, `save`, `saveAs`, `rename`, `delete`, `setDefault`, `copy`, `_dispatchEvent` su `document`, `_init`) con comportamento identico all'attuale: globali `getLayout/setLayout`, routes da `RaccoonLayoutsConfig.routes` (stesse chiavi di oggi, default costruiti da `endpoints()`), nessun header v2. `_locale` default = `config('raccoon_layouts.locale') ?? locale()`. Un solo `console.warn('[raccoon-layouts] API globale deprecata: usare RaccoonLayouts.attach()')` al primo uso di un metodo legacy (escluso `_init`). `_init` a DOMContentLoaded **solo se** esiste `#raccoon-layouts-select` o `typeof window.getLayout === 'function'`.

- [x] **Step 1:** `ScriptsViewTest` (render di `Blade::render('@raccoonLayoutsScripts')` con utente autenticato):
  - `test_script_contains_guard_and_endpoints` — contiene `__v2`, `X-Raccoon-Layouts`, l'URL `/raccoon-layouts/page/__KEY__`.
  - `test_script_uses_group_endpoints` — con rotte in gruppo `meridian.` (setup Task 2) contiene `/meridian/raccoon-layouts/__ID__/copy`.
  - `test_script_messages_follow_locale` — `locale=null`, app `it` → contiene `Salva come...`.
  - `test_script_renders_twice_without_error` — `Blade::render('@raccoonLayoutsScripts @raccoonLayoutsScripts')` non lancia; il JS contiene il guard.
  - `test_rendered_js_is_valid` — scrive il contenuto dei tag `<script>` in un file temporaneo e lancia `node tests/js/check-scripts.mjs <file>` (usa `node --check` via `child_process` o `new Function`); exit code 0. Skip se `node` non disponibile.
- [x] **Step 2:** FAIL. **Step 3:** Implementare la vista. **Step 4:** `composer test` → PASS.
- [x] **Step 5:** Commit `feat: API JS per istanza (RaccoonLayouts.attach) con istanza legacy compatibile`.

### Task 9: Vista dropdown nuova, binding data-rl, legacy spostata, pubblicazione

**Files:**
- Create: `resources/views/legacy/dropdown.blade.php` (contenuto attuale di `dropdown.blade.php`), `tests/Feature/DropdownViewTest.php`
- Modify: `resources/views/dropdown.blade.php` (nuova), `resources/views/scripts.blade.php` (aggiunge `bindView`), `src/RaccoonLayoutsServiceProvider.php`

**Interfaces:**
- Directive `@raccoonLayoutsDropdown($params)`: senza `key` → `raccoon-layouts::legacy.dropdown`; con `key` → `raccoon-layouts::dropdown`.
- Legacy view: identica all'attuale salvo i listener `raccoon-layouts:*` su `document` che iniziano con `if (e.target !== document) return;`.
- Nuova vista: wrapper `<div class="raccoon-layouts__wrapper {class}" data-raccoon-layouts-key="{key}" @if(id) id="{id}" @endif @if(grid) data-raccoon-layouts-grid="{grid}" @endif>`; stessi elementi/classi BEM dell'attuale ma senza `id`, con `data-rl` = `select`, `menu-trigger`, `menu`, `item-save`, `item-save-as`, `item-rename`, `item-copy`, `item-set-default`, `item-toggle-public`, `item-delete`; testi resi server-side da `RaccoonLayouts::messages()`; nessuno `<script>` nella vista.
- `bindView(instance, el)` in scripts (lavora solo via `[data-rl=…]` dentro `el`):
  - `select`: se è `<select>`, ricrea le option (prima = placeholder `t('placeholder')` valore `''`) a ogni evento che cambia `layouts`; segue `selectedId`; `change` → `load(id)` o `reset()`.
  - voci: click → (ignora se `aria-disabled="true"`) chiude il menu → `save(selectedId)` | `promptSaveAs()` | `promptRename` | `copy` | `setDefault` | `togglePublic` | `confirmDelete`.
  - stato: `aria-disabled` su `item-save,item-rename,item-set-default,item-toggle-public,item-delete` se nessuna selezione o `!is_owner`; `item-copy` se nessuna selezione. `item-toggle-public`: testo `makePrivate` se pubblico altrimenti `makePublic`; `hidden` se `!canPublish && !is_public`.
  - menu: solo se esiste `[data-rl=menu-trigger]`, toggle `hidden` su `[data-rl=menu]` + `aria-expanded`; chiusura su click esterno e `Escape`. (Una vista Tabler con `data-bs-toggle` omette `data-rl=menu-trigger`.)
  - auto-attach a DOMContentLoaded: per ogni `[data-raccoon-layouts-grid]` non ancora agganciato → `attach(window[name], { key, container: el })`; se `window[name]` manca → `console.warn`.
- Provider: publish tag `raccoon-layouts-views` → `[__DIR__.'/../resources/views/dropdown.blade.php' => resource_path('views/vendor/raccoon-layouts/dropdown.blade.php')]` (solo questo file).

- [x] **Step 1:** `DropdownViewTest`:
  - `test_without_key_renders_legacy_markup` — contiene `id="raccoon-layouts-select"` e `e.target !== document`.
  - `test_with_key_renders_hooks_without_ids` — `@raccoonLayoutsDropdown(['key' => 'clienti.esposizioni', 'grid' => 'gridA'])` contiene `data-raccoon-layouts-key="clienti.esposizioni"`, `data-raccoon-layouts-grid="gridA"`, `data-rl="item-toggle-public"`, nessun `id="raccoon-layouts-`.
  - `test_two_dropdowns_have_no_duplicate_ids` — due chiavi diverse nella stessa render → nessun attributo `id=` ripetuto.
  - `test_key_is_escaped` — `key` con `"` → escaped.
  - `test_publish_tag_contains_only_new_view` — `ServiceProvider::pathsToPublish(RaccoonLayoutsServiceProvider::class, 'raccoon-layouts-views')` ha 1 voce che termina con `dropdown.blade.php` e non contiene `legacy`.
  - `test_rendered_js_is_valid` (Task 8) resta verde.
- [x] **Step 2:** FAIL. **Step 3:** Implementare. **Step 4:** PASS.
- [x] **Step 5:** Commit `feat: dropdown con hook data-rl per più griglie, vista pubblicabile`.

### Task 10: Demo e verifica nel browser

**Files:**
- Create: `demo/build.php`, `demo/.gitignore` (`/index.html`, `/legacy.html`)

**Interfaces:**
- `php -d extension=pdo_sqlite demo/build.php` avvia un'app Testbench (riusa `Orchestra\Testbench\Foundation\Application::create` o `Tests\TestCase` setup), utente autenticato, e scrive due file statici:
  - `demo/index.html`: due griglie `RaccoonGrid` (IIFE da `../../raccoon-tables/dist/raccoon-tables.iife.js`, path relativo) con chiavi `demo.ordini` e `demo.clienti`, una con `@raccoonLayoutsDropdown(['key'=>…, 'grid'=>'gridA'])`, l'altra con `attach` manuale e `configure({ui})` che logga su `console` invece dei dialog nativi; `@raccoonLayoutsScripts` incluso due volte.
  - `demo/legacy.html`: pagina 1.0.x (globali `getLayout/setLayout/resetLayout` su una griglia, `@raccoonLayoutsDropdown` senza key) **più** una griglia `attach`.
  - Entrambe includono uno shim `fetch` in-memory che imita le rotte (store/update/delete/default/copy/index v1 e v2 secondo l'header).
- [x] **Step 1:** Generare la demo e aprirla in Chrome (`file:///…/demo/index.html`).
- [x] **Step 2:** Verificare a mano e annotare l'esito: Salva come su griglia A non cambia la select di B; Carica/Reset applicano il layout giusto alla griglia giusta; Rendi pubblico/privato cambia testo; errori 422 passano da `notify`; nessun errore in console; un solo fetch iniziale per istanza nonostante il doppio script.
- [x] **Step 3:** In `legacy.html`: la select legacy si popola, Salva/Elimina funzionano, eventi della griglia `attach` non ricostruiscono la select legacy, un solo warning di deprecazione.
- [x] **Step 4:** Commit `chore: demo statica per verifica manuale`.

### Task 11: Documentazione, changelog, rilascio

**Files:**
- Modify: `README.md`
- Create: `CHANGELOG.md`

- [x] **Step 1:** README: nuova sezione iniziale "Integrazione (consigliata)" — config `register_routes=false` + `RaccoonLayouts::routes()` in gruppo (esempio Meridian con `name('meridian.')` e `route_name_prefix`), `attach` con `key`, eventi e `detail`, contratto `ui` (prompt/confirm/notify) con esempio Tabler, vista pubblicabile (`vendor:publish --tag=raccoon-layouts-views`) e hook `data-rl` (tabella), modalità solo-API, header `X-Raccoon-Layouts: 2` e regole di validazione, `publish_gate` (esempio `Gate::define`), regola "solo il proprietario modifica/elimina, anche i layout pubblici", migrazione opzionale (`vendor:publish --tag=raccoon-layouts-migrations` + `migrate`, cosa fa ai duplicati), traduzioni (`raccoon-layouts-lang`, `locale => null`). Sezioni esistenti spostate sotto "Legacy (deprecated, rimosse in 2.0)". Corretto il riferimento a Packagist/tag.
- [x] **Step 2:** `CHANGELOG.md` con voce `1.1.0 — 2026-12-22`: Added / Deprecated / Notes compatibilità.
- [x] **Step 3:** `composer test` → PASS completo; `composer validate` → valid.
- [x] **Step 4:** Commit `docs: README integrazione 1.1.0 e CHANGELOG`.
- [x] Review finale fix 1: migrazione opzionale in database/migrations/optional con tag raccoon-layouts-unique-indexes
- [x] Review finale fix 2: violazioni unique -> 422 (store/update), copy legacy con retry uniqueName
- [x] Review finale fix 3-4: action nel payload notify, deprecazione solo dai metodi dati (messaggio inglese)
- [x] Review finale fix 6-8: liste in LayoutDataRules + KEY_REGEX /D, where con closure, messages() merge su en
- [x] Review finale fix 5,9 + docs: README e CHANGELOG
- [x] Review finale: composer test + validate, commit, report
- [ ] **Step 5:** **Chiedere conferma all'utente** prima di: `git push`, `git tag 1.1.0`, `git push origin 1.1.0`.
