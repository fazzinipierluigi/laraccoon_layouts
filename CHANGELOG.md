# Changelog

## 1.1.0 — 2026-12-22

### Added

- API JavaScript per istanza `RaccoonLayouts.attach(grid, { key, container, ui, autoloadDefault })` e `RaccoonLayouts.configure()`: più griglie per pagina, chiave esplicita, eventi per istanza, nessuna funzione globale.
- UI sostituibile (`prompt`, `confirm`, `notify`).
- Dropdown con `key` basato sugli hook `data-rl`, parametri `id` e `grid` (auto-attach), vista pubblicabile (`raccoon-layouts-views`).
- `register_routes`, `route_name_prefix` e `RaccoonLayouts::routes()` per registrare le rotte nel gruppo dell'app; rotte con nome `raccoon-layouts.*`.
- Controller `DatagridLayoutController`.
- Validazione di `layout_data`, chiave e nome unico per le richieste con header `X-Raccoon-Layouts: 2` (`max_layout_bytes`).
- `publish_gate` per decidere chi può rendere pubblico un layout; voce "Rendi pubblico/privato" e `meta.can_publish`.
- Migrazione opzionale con indici unici su nome e predefinito, pubblicata con un tag dedicato (`raccoon-layouts-unique-indexes`): `raccoon-layouts-migrations` pubblica solo la creazione della tabella, come nella 1.0.x.
- Traduzioni in `lang/` (`raccoon-layouts-lang`), `locale => null` per seguire la lingua dell'app.
- Campo `is_owner` nei layout restituiti dal server.

### Changed

- Impostare come predefinito il layout che lo è già non lo rimuove più (bug della 1.0.x). L'operazione è ora transazionale.
- Un `{id}` non numerico risponde 404.
- Gli URL usati dal JavaScript legacy includono il base path della richiesta (installazioni in sottocartella).
- Inserire due volte `@raccoonLayoutsScripts` non ripete più il caricamento.
- Il dropdown legacy ignora gli eventi delle istanze `attach`.
- Con gli indici unici, un nome duplicato (anche da richieste legacy o in concorrenza) risponde 422 con `errors.name` invece di 500; la copia aggiunge il suffisso `(2)`, `(3)`, ...
- Validazione v2: `columns`, `sort`, `filters` e `rowGroups` devono essere liste JSON (non oggetti); la chiave non accetta un a capo finale.
- Una lingua fornita dall'app solo in parte viene completata con i testi inglesi.

### Deprecated

Rimossi nella 2.0:

- API JavaScript globale (`RaccoonLayouts.load/save/...` con `getLayout`, `setLayout`, `resetLayout` globali). Il primo uso di un metodo dati (`load`, `save`, `saveAs`, `rename`, `delete`, `setDefault`, `copy`) scrive in console `[raccoon-layouts] The global API is deprecated: use RaccoonLayouts.attach()`; `t()` e `setLocale()` no;
- `@raccoonLayoutsDropdown` senza `key`;
- `page_key_strategy` (chiave calcolata dall'URL o dal nome della rotta);
- `LayoutController` (usare `DatagridLayoutController`).

### Notes

- Aggiornando dalla 1.0.x non serve cambiare nulla. Consigliato `php artisan view:clear`.
- Viste pubblicate con la 1.0.0–1.0.2: il vecchio dropdown resta valido per i dropdown senza `key` (quelli con `key` usano la vista del pacchetto, con un warning nel log). Un vecchio `scripts.blade.php` pubblicato nasconde la nuova API: farne un backup e cancellarlo.
- `vendor:publish --tag=raccoon-layouts-views --force` sovrascrive una vista personalizzata: fare prima un backup.
- La migrazione opzionale rinomina i nomi duplicati (`Nome (2)`, ...) e conserva il predefinito più recente. Dopo averla applicata, un salvataggio o una rinomina legacy con nome duplicato risponde 422 (mostrato dall'`alert` del dropdown legacy).
- Un vecchio `dropdown.blade.php` pubblicato (1.0.0–1.0.2) non ignora gli eventi delle istanze `attach`: sostituirlo o cancellarlo prima di usare `attach` con `container` sulla stessa pagina.
