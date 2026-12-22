# laraccoon-layouts

Laravel package per il salvataggio e la gestione dei layout di [Raccoon Tables](https://github.com/fazzinipierluigi/raccoon-tables).

- [Integrazione (consigliata)](#integrazione-consigliata)
- [Aggiornamento da 1.0.x](#aggiornamento-da-10x)
- [Configurazione](#configurazione)
- [API HTTP](#api-http)
- [Legacy (deprecated, rimosse in 2.0)](#legacy-deprecated-rimosse-in-20)

Le novità di ogni versione sono nel [CHANGELOG](CHANGELOG.md).

---

## Integrazione (consigliata)

API per istanza: più griglie per pagina, chiave scelta da chi integra, rotte dentro i permessi dell'app, interfaccia sostituibile, nessuna funzione globale.

### Installazione

```bash
composer require fazzinipierluigi/laraccoon-layouts:^1.1
php artisan vendor:publish --tag=raccoon-layouts-config
php artisan vendor:publish --tag=raccoon-layouts-migrations
php artisan migrate
```

Il service provider viene registrato con la package auto-discovery.

> Il tag `raccoon-layouts-migrations` pubblica solo la creazione della tabella, come nella 1.0.x. Gli [indici unici](#migrazione-opzionale-indici-unici) sono opzionali e hanno un tag a parte (`raccoon-layouts-unique-indexes`).

> Le versioni sono pubblicate come tag git. Se Composer non trova una versione stabile, verifica che il pacchetto sia registrato e aggiornato su Packagist (oppure dichiaralo in `repositories` come repository `vcs`).

### Avvio rapido

La pagina deve avere il meta CSRF (oppure passa il token con `RaccoonLayouts.configure({ csrfToken })`).

```blade
<meta name="csrf-token" content="{{ csrf_token() }}">

@raccoonLayoutsDropdown(['key' => 'clienti.esposizioni', 'id' => 'layout-esposizioni'])
<div id="griglia-esposizioni"></div>

@raccoonLayoutsScripts
<script>
    const grid = new RaccoonGrid(/* ... */);   // la tua griglia Raccoon Tables

    const layouts = RaccoonLayouts.attach(grid, {
        key: 'clienti.esposizioni',
        container: '#layout-esposizioni',
    });
</script>
```

- `@raccoonLayoutsScripts` definisce `window.RaccoonLayouts`: va messo **prima** delle chiamate a `attach`. Metterlo due volte nella pagina non ha effetti.
- La **chiave** identifica la tabella, non la pagina: deve rispettare `^[A-Za-z0-9._:-]{1,40}$`. Usando la stessa chiave in pagine diverse (es. le esposizioni nella scheda cliente) i layout sono condivisi.
- Più griglie: un dropdown (o nessuno) e una chiamata `attach` per ciascuna, con chiavi diverse.

### `attach` e l'istanza

```js
const inst = RaccoonLayouts.attach(grid, {
    key: 'clienti.esposizioni',   // obbligatoria
    container: '#layout-esposizioni', // opzionale: elemento o selettore
    ui: { prompt, confirm, notify },  // opzionale: override per questa istanza
    autoloadDefault: true,        // default: applica il layout predefinito dell'utente al primo caricamento
});
```

`grid` è un oggetto con `getLayout()` e `setLayout(layout)`, più `resetLayout()` opzionale (senza, il reset riapplica il layout che la griglia aveva al momento di `attach`). `attach` lancia un errore se la chiave non è valida, se mancano i metodi o se il selettore `container` non trova nulla.

| Metodo | Effetto |
|--------|---------|
| `refresh()` | Ricarica l'elenco dal server (lo fa già `attach`) |
| `load(id)` / `reset()` | Applica un layout alla griglia / torna al layout iniziale |
| `save(id)` | Sovrascrive il layout con quello corrente della griglia |
| `saveAs(name, isPublic)` | Crea un nuovo layout |
| `rename(id, name)` / `copy(id)` / `delete(id)` | Rinomina, duplica, elimina |
| `setDefault(id)` / `setPublic(id, bool)` | Imposta il predefinito / la visibilità |
| `promptSaveAs()`, `promptRename(id)`, `confirmDelete(id)` | Come sopra, passando dalla UI; risolvono `null` se annullate |
| `togglePublic(id)` | Inverte la visibilità |
| `on(evento, fn)` / `off(evento, fn)` | Ascolta gli eventi |
| `detach()` | Scollega l'istanza: rimuove i listener e ignora le richieste in corso |

Le azioni restituiscono una Promise (rigettata in caso di errore). Proprietà utili: `key`, `grid`, `layouts`, `selectedId`, `canPublish`, `container`.

### Eventi

Ogni evento arriva ai callback di `inst.on(nome, fn)` e, se c'è un `container`, anche come `CustomEvent` `raccoon-layouts:<nome>` sul container (con bubbling). Le istanze `attach` **non** emettono su `document`; un listener su `document` li riceve comunque per bubbling, quindi controlla `detail.key`.

`detail` è sempre `{ instance, key, data }`:

| Nome | `detail.data` |
|------|---------------|
| `loaded` | array dei layout |
| `selected` | layout applicato, oppure `null` dopo un reset |
| `saved`, `saved-as`, `renamed`, `copied`, `default-set`, `visibility-changed` | oggetto layout |
| `deleted` | `{ id }` |
| `error` | `{ action, message, error }` |

```js
inst.on('saved-as', ({ key, data }) => console.log(key, data.name));

document.querySelector('#layout-esposizioni')
    .addEventListener('raccoon-layouts:error', (e) => console.warn(e.detail.data.message));
```

### UI sostituibile: `prompt`, `confirm`, `notify`

| Callback | Argomento | Valore di ritorno (anche in una Promise) |
|----------|-----------|------------------------------------------|
| `prompt` | `{ title, label, value }` | stringa, oppure `null` se annullato |
| `confirm` | `{ title, message, danger }` | booleano |
| `notify` | `{ type, message, action }` | nessuno (oggi il pacchetto la chiama solo con `type: 'error'`; `action` è la stessa dell'evento `error`, es. `'saveAs'`) |

I default sono `window.prompt/confirm/alert`. Si sostituiscono per tutta la pagina con `configure` (o per istanza con l'opzione `ui`). Esempio con le modali Tabler/Bootstrap (adatta `bootstrap.Modal` a come il tuo bundle espone Bootstrap):

```js
function modale({ title, text, value, danger }) {
    return new Promise((resolve) => {
        const el = document.createElement('div');
        el.className = 'modal fade';
        el.tabIndex = -1;
        el.innerHTML = `
            <div class="modal-dialog modal-sm modal-dialog-centered">
              <form class="modal-content">
                <div class="modal-header"><h5 class="modal-title"></h5></div>
                <div class="modal-body"><label class="form-label"></label></div>
                <div class="modal-footer">
                  <button type="button" class="btn" data-bs-dismiss="modal">Annulla</button>
                  <button type="submit" class="btn ${danger ? 'btn-danger' : 'btn-primary'}">OK</button>
                </div>
              </form>
            </div>`;
        el.querySelector('.modal-title').textContent = title;
        el.querySelector('.form-label').textContent = text;

        let input = null;
        if (value !== undefined) {
            input = document.createElement('input');
            input.className = 'form-control';
            input.value = value;
            el.querySelector('.modal-body').appendChild(input);
        }

        document.body.appendChild(el);
        const modal = new bootstrap.Modal(el);
        let result = input ? null : false;

        el.querySelector('form').addEventListener('submit', (e) => {
            e.preventDefault();
            result = input ? input.value : true;
            modal.hide();
        });
        el.addEventListener('shown.bs.modal', () => input && input.focus());
        el.addEventListener('hidden.bs.modal', () => {
            modal.dispose();
            el.remove();
            resolve(result);
        });
        modal.show();
    });
}

RaccoonLayouts.configure({
    ui: {
        prompt: (o) => modale({ title: o.title, text: o.label, value: o.value || '' }),
        confirm: (o) => modale({ title: o.title, text: o.message, danger: o.danger }),
        notify: (o) => mostraToast(o.type, o.message), // il toast/alert Tabler della tua app
    },
});
```

`configure` accetta anche:

- `csrfToken`;
- `i18n`: `{ chiave: testo }`, per i testi generati da JavaScript (finestre, errori, placeholder della select, voce pubblico/privato). Le voci di menu sono scritte lato server: per cambiarle usa le [traduzioni](#traduzioni);
- `endpoints`: `{ index, store, update, destroy, default, copy }`, con i segnaposto `__KEY__` e `__ID__`. Gli URL sono usati **così come sono** (nessun prefisso per installazioni in sottocartella).

Chiama `configure` prima di `attach`.

### Il dropdown e la vista pubblicabile

`@raccoonLayoutsDropdown` con `key` genera il markup dell'istanza, senza id fissi.

| Parametro | Significato |
|-----------|-------------|
| `key` | obbligatorio per il nuovo markup (senza, si ottiene quello [legacy](#legacy-deprecated-rimosse-in-20)) |
| `id` | id del wrapper |
| `class` | classi aggiuntive del wrapper |
| `grid` | nome di una variabile globale con la griglia: collega l'istanza da solo |

Con `grid` non serve chiamare `attach` (non fare entrambe le cose sullo stesso dropdown):

```blade
@raccoonLayoutsDropdown(['key' => 'clienti.esposizioni', 'grid' => 'gridEsposizioni'])
```

> L'auto-attach legge `window['gridEsposizioni']` al `DOMContentLoaded`. Griglie dichiarate con `let`/`const`, dentro moduli o create in un handler `DOMContentLoaded` registrato dopo lo script **non vengono trovate**: in quei casi usa `attach`.

Per riscrivere il markup:

```bash
php artisan vendor:publish --tag=raccoon-layouts-views
```

Crea `resources/views/vendor/raccoon-layouts/dropdown.blade.php`. Il JavaScript lavora solo sugli attributi `data-rl`, non su tag o classi:

| Hook | Elemento |
|------|----------|
| `data-rl="select"` | `<select>` dei layout (riempita da JS: deve essere una vera `<select>`) |
| `data-rl="menu-trigger"` | apre/chiude il menu (opzionale) |
| `data-rl="menu"` | menu gestito dal trigger (inizialmente `hidden`) |
| `data-rl="item-save"` | Salva |
| `data-rl="item-save-as"` | Salva come |
| `data-rl="item-rename"` | Rinomina |
| `data-rl="item-copy"` | Copia |
| `data-rl="item-set-default"` | Imposta predefinito |
| `data-rl="item-toggle-public"` | Rendi pubblico/privato |
| `data-rl="item-delete"` | Elimina |
| `data-rl-label` | dentro `item-toggle-public`: riceve il testo (per non perdere le icone) |

Regole per la vista personalizzata:

- **mantieni in testa la guardia `@if(empty($params['key']))`** della vista originale: i dropdown senza chiave arrivano ancora qui dalle viste compilate dalla 1.0.x;
- mantieni l'attributo `data-raccoon-layouts-key` (e `data-raccoon-layouts-grid` se usi `grid`);
- deve contenere almeno un attributo `data-rl=`: senza, viene considerata una copia 1.0.x e ignorata per i dropdown con chiave;
- le opzioni sono create solo dentro una vera `<select>` con `data-rl="select"`: se al suo posto vuoi un altro componente (lista, combobox senza `<select>` sotto), usa la [modalità solo API](#solo-api-senza-markup);
- le voci che non ti servono si possono omettere. Quelle non utilizzabili ricevono `aria-disabled="true"`.

Esempio Tabler con il dropdown di Bootstrap: **ometti `data-rl="menu-trigger"`** quando usi `data-bs-toggle` (e non mettere `hidden` sul menu).

```blade
{{-- dentro il ramo @else della guardia --}}
<div class="d-flex gap-2 {{ $params['class'] ?? '' }}" data-raccoon-layouts-key="{{ $params['key'] }}"
     @if(!empty($params['id'])) id="{{ $params['id'] }}" @endif
     @if(!empty($params['grid'])) data-raccoon-layouts-grid="{{ $params['grid'] }}" @endif>
    <select class="form-select" data-rl="select"></select>
    <div class="dropdown">
        <button type="button" class="btn dropdown-toggle" data-bs-toggle="dropdown">{{ __('raccoon-layouts::raccoon-layouts.menuBtn') }}</button>
        <div class="dropdown-menu dropdown-menu-end">
            <a href="#" class="dropdown-item" data-rl="item-save">{{ __('raccoon-layouts::raccoon-layouts.save') }}</a>
            <a href="#" class="dropdown-item" data-rl="item-save-as">{{ __('raccoon-layouts::raccoon-layouts.saveAs') }}</a>
            <a href="#" class="dropdown-item" data-rl="item-rename">{{ __('raccoon-layouts::raccoon-layouts.rename') }}</a>
            <a href="#" class="dropdown-item" data-rl="item-copy">{{ __('raccoon-layouts::raccoon-layouts.copy') }}</a>
            <a href="#" class="dropdown-item" data-rl="item-set-default">{{ __('raccoon-layouts::raccoon-layouts.setDefault') }}</a>
            <a href="#" class="dropdown-item" data-rl="item-toggle-public"><span data-rl-label></span></a>
            <div class="dropdown-divider"></div>
            <a href="#" class="dropdown-item text-danger" data-rl="item-delete">{{ __('raccoon-layouts::raccoon-layouts.delete') }}</a>
        </div>
    </div>
</div>
```

```css
.dropdown-item[aria-disabled="true"] { opacity: .5; pointer-events: none; }
```

> `__()` usa la lingua dell'app; la vista del pacchetto usa invece quella di `raccoon_layouts.locale`. Con `locale => null` coincidono.

Se sostituisci la `<select>` con una combobox costruita sopra di essa (es. Tom Select), risincronizzala negli eventi `loaded`, `selected`, ecc.: i callback registrati con `on` vengono eseguiti dopo l'aggiornamento della select.

### Solo API, senza markup

Ometti `container` e il dropdown: usa metodi ed eventi con i tuoi componenti.

```js
const inst = RaccoonLayouts.attach(grid, { key: 'clienti.esposizioni' });

inst.on('loaded', ({ data }) => miaCombobox.setOptions(data));
miaCombobox.onChange((id) => (id ? inst.load(id) : inst.reset()));
pulsanteSalva.onclick = () => inst.promptSaveAs();
```

Ogni layout ha `id`, `name`, `layout_data`, `is_public`, `is_default` e `is_owner`.

### Rotte dentro i permessi dell'app

Di default il pacchetto registra le rotte con il middleware `['web', 'auth']`. Per metterle in un tuo gruppo (prefisso, ACL), disattiva la registrazione automatica:

```php
// config/raccoon_layouts.php
'register_routes'   => false,
'route_name_prefix' => 'meridian.raccoon-layouts.',
'locale'            => null,
```

e chiama `RaccoonLayouts::routes()` nel gruppo. Esempio per Meridian:

```php
// routes/web.php
use Fazzinipierluigi\LaraccoonLayouts\RaccoonLayouts;
use Illuminate\Support\Facades\Route;

Route::middleware(['web', 'auth', 'acl']) // 'acl': il middleware di just-a-gate registrato nell'app
    ->prefix('meridian')
    ->name('meridian.')
    ->group(function () {
        RaccoonLayouts::routes(); // /meridian/raccoon-layouts/..., nomi meridian.raccoon-layouts.*
    });
```

- `routes()` non aggiunge middleware: protezione e autenticazione sono quelle del gruppo (l'utente deve essere autenticato).
- `RaccoonLayouts::routes(['prefix' => 'layouts'])` cambia il segmento `raccoon-layouts`.
- `route_name_prefix` deve coincidere con il nome effettivo delle rotte: serve a generare gli URL passati a JavaScript.
- Il controller è `DatagridLayoutController`: le ACL che derivano la chiave dal nome del controller (just-a-gate) useranno quella.
- Azioni: `index`, `store`, `update`, `destroy`, `setDefault`, `copy`.

### Validazione

Le istanze `attach` mandano l'header `X-Raccoon-Layouts: 2`, che attiva le regole seguenti. **Le richieste legacy (senza header) sono validate come nella 1.0.x.**

| Campo | Regola |
|-------|--------|
| `page_key` (e chiave dell'elenco) | `^[A-Za-z0-9._:-]{1,40}$` |
| `name` | obbligatorio, max 255, spazi esterni rimossi, unico per utente e chiave |
| `layout_data` | array; JSON di al massimo `max_layout_bytes` byte (default 65536) |
| `layout_data.columns` | obbligatorio e non vuoto, max 500; ogni voce: `id` (stringa, obbligatoria, max 191), `hidden` (booleano), `width` (0–10000), `pinned` (`left`, `right` o `null`) |
| `layout_data.sort` | opzionale, max 50; `columnId` obbligatorio, `dir` `ASC` o `DESC` |
| `layout_data.filters` | opzionale, max 100; `columnId` e `sign` obbligatori, `value` libero |
| `layout_data.pagination` | opzionale; `page` intero ≥ 1, `pageSize` intero 1–10000 |
| `layout_data.rowGroups` | opzionale, max 50 stringhe |

`sign` (FilterSign di Raccoon Tables): `=`, `!=`, `==`, `!==`, `>`, `<`, `>=`, `<=`, `a_`, `_a`, `regex`, `empty`, `!empty`, `+`, `-`, `in`, `T`, `F`.

`columns`, `sort`, `filters` e `rowGroups` devono essere liste JSON (`[...]`), non oggetti. Le chiavi non elencate vengono **scartate**. In caso di 422 `notify` riceve il primo messaggio di validazione.

### Chi può pubblicare: `publish_gate`

```php
// config/raccoon_layouts.php
'publish_gate' => 'raccoon-layouts.publish',

// app/Providers/AppServiceProvider.php, in boot()
Gate::define('raccoon-layouts.publish', fn (User $user) => $user->is_admin);
```

- `null` (default): chiunque può pubblicare.
- Il controllo si applica solo al passaggio da privato a pubblico (anche dalle pagine legacy): 403 se negato. Un layout già pubblico resta gestibile dal proprietario, che può sempre renderlo privato.
- L'elenco (v2) espone `meta.can_publish`; la voce "Rendi pubblico" è nascosta quando è `false` e il layout è privato.

### Proprietà dei layout

I layout pubblici sono visibili, applicabili e copiabili da tutti. **Solo il proprietario** può modificarli, rinominarli, eliminarli o impostarli come predefiniti: agli altri il server risponde 404. La copia è sempre privata e non predefinita. Per ogni utente e chiave c'è al massimo un predefinito.

### Migrazione opzionale: indici unici

Il pacchetto funziona senza. Garantisce anche nel database il nome unico e il predefinito unico per utente e chiave. Ha un tag dedicato, quindi non viene pubblicata dai normali passi di installazione:

```bash
php artisan vendor:publish --tag=raccoon-layouts-unique-indexes
php artisan migrate
```

Fai un backup prima. La migrazione sistema i duplicati esistenti:

- i nomi ripetuti diventano `Nome (2)`, `Nome (3)`, ...;
- tra più predefiniti resta solo quello aggiornato più di recente.

Attenzione:

- dopo averla applicata, anche le pagine **legacy (1.0.x)** non possono più salvare o rinominare un layout con un nome già usato: il server risponde 422 (`errors.name`), che il dropdown legacy mostra nel suo `alert`. La copia legacy resta `Copia di X` e, se quel nome è già usato, diventa `Copia di X (2)`, `Copia di X (3)`, ...;
- l'indice sul predefinito è creato su MySQL, MariaDB, PostgreSQL e SQLite; sugli altri driver solo quello sul nome;
- su SQLite il rollback richiede SQLite ≥ 3.35.

### Traduzioni

Testi inclusi: `en`, `it`, `es`, `fr`, `de`.

- `locale => 'en'` (default): testi inglesi, come nella 1.0.x;
- `locale => null`: segue `app()->getLocale()` (lingua senza traduzioni: `en`);
- per modificarli: `php artisan vendor:publish --tag=raccoon-layouts-lang`, che crea `lang/vendor/raccoon-layouts/{lingua}/raccoon-layouts.php`;
- per aggiungere una lingua crea `lang/vendor/raccoon-layouts/{lingua}/raccoon-layouts.php`: le righe che mancano restano in inglese.

---

## Aggiornamento da 1.0.x

Con `composer update` non serve cambiare nulla: rotte, pagine, payload ed eventi legacy restano compatibili. Ripetere i passi di installazione (`vendor:publish --tag=raccoon-layouts-migrations` + `migrate`) non applica la migrazione opzionale, che ha un tag a parte.

- Consigliato: `php artisan view:clear`.
- Se hai pubblicato le viste con la 1.0.0–1.0.2 (`resources/views/vendor/raccoon-layouts/`):
  - il vecchio `dropdown.blade.php` continua a funzionare per i dropdown **senza chiave**; quelli con chiave usano la vista del pacchetto e viene scritto un warning nel log;
  - un vecchio `scripts.blade.php` pubblicato **nasconde la nuova API JavaScript**: fanne un backup e cancellalo;
  - il vecchio `dropdown.blade.php` non ignora gli eventi delle istanze `attach`: su una pagina che usa anche `attach` con `container`, quegli eventi arrivano al dropdown legacy e lo rompono. Prima di mescolare le due API fanne un backup e sostituiscilo (`vendor:publish --tag=raccoon-layouts-views --force`) o cancellalo.
- `php artisan vendor:publish --tag=raccoon-layouts-views --force` **sovrascrive** la vista personalizzata: fai prima un backup.

---

## Configurazione

```php
// config/raccoon_layouts.php
return [
    'register_routes'   => true,                  // false: chiama tu RaccoonLayouts::routes()
    'route_prefix'      => 'raccoon-layouts',     // prefisso URI delle rotte automatiche
    'route_name_prefix' => 'raccoon-layouts.',    // prefisso dei nomi usato per generare gli URL
    'middleware'        => ['web', 'auth'],       // solo rotte automatiche
    'user_model'        => App\Models\User::class,
    'page_key_strategy' => 'url',                 // deprecated: chiave implicita legacy
    'locale'            => 'en',                  // 'en' | 'it' | 'es' | 'fr' | 'de' | null (lingua dell'app)
    'publish_gate'      => null,                  // ability Gate per pubblicare; null: tutti
    'max_layout_bytes'  => 65536,                 // richieste v2
];
```

Se hai già un config pubblicato con la 1.0.x, le chiavi mancanti prendono il valore di default.

---

## API HTTP

Prefisso di default `/raccoon-layouts`. Richiedono autenticazione e, per le scritture, il token CSRF in `X-CSRF-TOKEN`. Con `X-Raccoon-Layouts: 2` si applica la [validazione v2](#validazione).

| Metodo e URI | Nome rotta | Effetto |
|--------------|------------|---------|
| `GET page/{page_key}` | `raccoon-layouts.index` | Layout propri e pubblici per la chiave |
| `POST store` | `raccoon-layouts.store` | Crea (201) |
| `PUT {id}` | `raccoon-layouts.update` | `name`, `layout_data`, `is_public` (tutti opzionali) |
| `DELETE {id}` | `raccoon-layouts.destroy` | Elimina: `{"message": "Deleted"}` |
| `POST {id}/default` | `raccoon-layouts.default` | Imposta il predefinito (ripetibile: resta predefinito) |
| `POST {id}/copy` | `raccoon-layouts.copy` | Duplica un layout proprio o pubblico (201) |

`GET page/{page_key}` senza header restituisce un array; con l'header v2 restituisce:

```json
{
    "data": [
        {
            "id": 1,
            "user_id": 42,
            "name": "Layout Mensile",
            "layout_data": { "columns": [{ "id": "nome" }] },
            "is_public": false,
            "is_default": true,
            "is_owner": true
        }
    ],
    "meta": { "can_publish": true }
}
```

Body di `POST store`:

```json
{
    "name": "Il mio layout",
    "page_key": "clienti.esposizioni",
    "layout_data": { "columns": [{ "id": "nome", "width": 200 }] },
    "is_public": false
}
```

Il nome della copia: con l'header v2 è il prefisso tradotto (`copyPrefix`) più il nome, reso unico con ` (2)`, ` (3)`, ...; senza header è `Copia di <nome>`, come nella 1.0.x.

| Codice | Causa |
|--------|-------|
| 401 | Utente non autenticato |
| 403 | Pubblicazione non permessa (`publish_gate`) |
| 404 | Layout inesistente o non tuo, oppure `{id}` non numerico |
| 419 | Token CSRF mancante o scaduto |
| 422 | Validazione fallita: il body contiene `errors` |

---

## Legacy (deprecated, rimosse in 2.0)

L'API 1.0.x (funzioni globali, dropdown senza `key`, chiave calcolata dall'URL, `LayoutController`) continua a funzionare. Il primo uso di un metodo dati dell'API globale (`load`, `save`, `saveAs`, `rename`, `delete`, `setDefault`, `copy`; non `t` né `setLocale`) scrive in console `[raccoon-layouts] The global API is deprecated: use RaccoonLayouts.attach()`. L'istanza legacy carica i layout solo se la pagina ha il dropdown senza chiave, le funzioni globali `getLayout`/`setLayout` o `window.RaccoonLayoutsConfig`.

### Script nello stack Blade

La direttiva `@raccoonLayoutsScripts` emette il tag `<script>` inline. Se vuoi controllarne il posizionamento con lo stack di Blade, aggiungi nel tuo layout base (es. `layouts/app.blade.php`) prima di `</body>`:

```blade
@stack('scripts')
```

Poi nella tua view usa:

```blade
@push('scripts')
    @raccoonLayoutsScripts
@endpush
```

Oppure includi direttamente la direttiva dove preferisci:

```blade
@raccoonLayoutsScripts
```

### Direttive senza `key`

#### Esempio completo di una pagina con Raccoon Tables

```blade
<!DOCTYPE html>
<html lang="it">
<head>
    <meta charset="UTF-8">
    <meta name="csrf-token" content="{{ csrf_token() }}">
    <title>La mia tabella</title>
</head>
<body>

    <!-- Pannello di gestione layout -->
    @raccoonLayoutsDropdown(['class' => 'my-toolbar'])

    <!-- Tabella Raccoon -->
    <div id="my-table"></div>

    <!-- Script Raccoon Tables (esempio) -->
    <script src="/path/to/raccoon-tables.js"></script>
    <script>
        var table = new RaccoonTable('#my-table', { /* opzioni */ });
    </script>

    <!-- Script di gestione layout (deve stare dopo Raccoon Tables) -->
    @raccoonLayoutsScripts

</body>
</html>
```

#### @raccoonLayoutsDropdown con classe personalizzata

```blade
@raccoonLayoutsDropdown(['class' => 'toolbar__layouts'])
```

#### @raccoonLayoutsScripts con pageKey manuale

```blade
<script>
    window.RaccoonLayoutsConfig = {
        pageKey: '{{ sha1("pagina-ordini") }}'
    };
</script>
@raccoonLayoutsScripts
```

### Stilizzazione: classi BEM del dropdown

Il dropdown emette markup con classi BEM `raccoon-layouts__*`. Nessuno stile inline è presente — personalizza liberamente con CSS.

| Classe | Elemento | Descrizione |
|--------|----------|-------------|
| `raccoon-layouts__wrapper` | `<div>` | Contenitore radice del pannello |
| `raccoon-layouts__select-group` | `<div>` | Wrapper attorno al `<select>` |
| `raccoon-layouts__select` | `<select>` | Dropdown per la selezione del layout |
| `raccoon-layouts__option` | `<option>` | Singola voce nel dropdown |
| `raccoon-layouts__option--placeholder` | `<option>` | Voce "Layout Standard" (nessun layout caricato) |
| `raccoon-layouts__menu-container` | `<div>` | Wrapper del menu a tendina azioni |
| `raccoon-layouts__btn--menu` | `<button>` | Bottone trigger del menu |
| `raccoon-layouts__menu` | `<ul>` | Menu a tendina delle azioni |
| `raccoon-layouts__menu-item` | `<li>` | Classe base voce menu |
| `raccoon-layouts__menu-item--save` | `<li>` | Voce "Salva" (aggiorna layout corrente; disabilitata su Standard) |
| `raccoon-layouts__menu-item--save-as` | `<li>` | Voce "Salva come" (crea nuovo layout; sempre abilitata) |
| `raccoon-layouts__menu-item--rename` | `<li>` | Voce "Rinomina" |
| `raccoon-layouts__menu-item--copy` | `<li>` | Voce "Copia" |
| `raccoon-layouts__menu-item--set-default` | `<li>` | Voce "Imposta Default" |
| `raccoon-layouts__menu-item--delete` | `<li>` | Voce "Elimina" |
| `raccoon-layouts__menu-item--danger` | `<li>` | Modificatore per azioni distruttive |
| `raccoon-layouts__menu-item--needs-selection` | `<li>` | Modificatore: voce disabilitata (`aria-disabled`) se nessun layout selezionato |
| `raccoon-layouts__menu-divider` | `<li>` | Separatore visivo nel menu |

#### Esempio CSS

```css
.raccoon-layouts__wrapper {
    display: flex;
    align-items: center;
    gap: 8px;
    padding: 8px;
    background: #f5f5f5;
    border-radius: 4px;
}

.raccoon-layouts__select {
    min-width: 200px;
    padding: 4px 8px;
    border: 1px solid #ccc;
    border-radius: 4px;
}

.raccoon-layouts__btn {
    padding: 4px 12px;
    border: 1px solid #999;
    border-radius: 4px;
    background: #fff;
    cursor: pointer;
}

.raccoon-layouts__btn:hover {
    background: #e8e8e8;
}

.raccoon-layouts__menu-item--danger {
    color: #c00;
}

.raccoon-layouts__menu-item[aria-disabled="true"] {
    opacity: 0.4;
    pointer-events: none;
}
```

### page_key calcolato

#### Come viene generato

Il `page_key` è un hash SHA1 calcolato server-side al momento del rendering della direttiva `@raccoonLayoutsScripts`. La strategia dipende dal valore di `page_key_strategy` nella configurazione:

| Strategia | Sorgente del hash | Esempio sorgente |
|-----------|-------------------|-----------------|
| `url` (default) | URL della richiesta senza query string (`request()->url()`) | `https://example.com/ordini` |
| `route_name` | Nome della route Laravel (`request()->route()->getName()`) | `ordini.index` |

La strategia `route_name` è consigliata quando l'URL contiene parametri variabili (es. `/clienti/{id}`) ma si vuole condividere lo stesso pool di layout.

#### Sovrascrivere il pageKey manualmente

Per usare un pageKey custom (utile per condividere layout tra URL diversi o per chiavi semantiche):

```blade
<script>
    window.RaccoonLayoutsConfig = {
        pageKey: '{{ sha1("chiave-semantica-custom") }}'
    };
</script>
@raccoonLayoutsScripts
```

Oppure con un hash già calcolato:

```blade
<script>
    window.RaccoonLayoutsConfig = {
        pageKey: 'a94a8fe5ccb19ba61c4c0873d391e987982fbbd3'
    };
</script>
@raccoonLayoutsScripts
```

> Il pageKey può avere al massimo 40 caratteri (colonna `page_key VARCHAR(40)`).

### Funzioni globali, eventi su `document`, rotte JS

#### Inizializzazione base

```blade
<meta name="csrf-token" content="{{ csrf_token() }}">

@raccoonLayoutsDropdown

<div id="my-raccoon-table"></div>

<script src="/js/raccoon-tables.js"></script>
<script>
    var myTable = new RaccoonTable('#my-raccoon-table', {
        columns: [ /* ... */ ],
        data: [ /* ... */ ]
    });
</script>

@raccoonLayoutsScripts
```

> `@raccoonLayoutsScripts` deve essere incluso **dopo** l'inizializzazione di Raccoon Tables, perché utilizza le funzioni globali `getLayout()`, `setLayout()` e `resetLayout()` esposte dal plugin.

#### Salvataggio programmatico

```javascript
// Aggiorna il layout correntemente selezionato (sovrascrive layout_data)
var id = 12;
RaccoonLayouts.save(id).then(function(layout) {
    console.log('Aggiornato:', layout.name);
});

// Crea un nuovo layout con nome specifico
RaccoonLayouts.saveAs('Layout Mensile').then(function(layout) {
    console.log('Creato con ID', layout.id);
});

// Crea un nuovo layout pubblico
RaccoonLayouts.saveAs('Layout Condiviso', true);
```

#### Risposta agli eventi

| Evento | `e.detail` | Quando |
|--------|-----------|--------|
| `raccoon-layouts:loaded` | `layout[]` | Lista layout fetchata all'init |
| `raccoon-layouts:saved` | oggetto layout | Layout corrente aggiornato via `save(id)` |
| `raccoon-layouts:saved-as` | oggetto layout | Nuovo layout creato via `saveAs(name)` |
| `raccoon-layouts:renamed` | oggetto layout | Layout rinominato |
| `raccoon-layouts:copied` | oggetto layout | Layout duplicato |
| `raccoon-layouts:default-set` | oggetto layout | Default impostato |
| `raccoon-layouts:deleted` | `{ id }` | Layout eliminato |

```javascript
document.addEventListener('raccoon-layouts:loaded', function(e) {
    console.log('Layout disponibili:', e.detail);
});

document.addEventListener('raccoon-layouts:saved', function(e) {
    console.log('Layout aggiornato:', e.detail.name);
});

document.addEventListener('raccoon-layouts:saved-as', function(e) {
    console.log('Nuovo layout creato con ID', e.detail.id);
});

document.addEventListener('raccoon-layouts:deleted', function(e) {
    console.log('Eliminato layout ID', e.detail.id);
});
```

#### Override delle routes JS

```blade
<script>
    window.RaccoonLayoutsConfig = {
        pageKey: '{{ sha1(request()->route()->getName()) }}',
        routes: {
            byPage: '/api/v2/raccoon-layouts/page/',
            store:  '/api/v2/raccoon-layouts/store',
            update: '/api/v2/raccoon-layouts/',
            destroy:'/api/v2/raccoon-layouts/',
            setDefault: function(id) { return '/api/v2/raccoon-layouts/' + id + '/default'; },
            copy:       function(id) { return '/api/v2/raccoon-layouts/' + id + '/copy'; }
        }
    };
</script>
@raccoonLayoutsScripts
```
