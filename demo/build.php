<?php

/**
 * Builds the static demo pages demo/index.html and demo/legacy.html (open them with file://).
 *
 *     php -d extension=pdo_sqlite demo/build.php
 *
 * The directives are rendered by a Testbench application; the routes are replaced by an in-memory
 * fetch shim. The grid comes from the sibling raccoon-tables repository (its dist/ must be built).
 */

use Fazzinipierluigi\LaraccoonLayouts\RaccoonLayoutsServiceProvider;
use Illuminate\Foundation\Auth\User;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\Blade;
use Orchestra\Testbench\Foundation\Application;

require __DIR__ . '/../vendor/autoload.php';

$app = Application::create();

$app['config']->set('app.key', 'base64:' . base64_encode(str_repeat('a', 32)));
$app['config']->set('database.default', 'testing');
$app['config']->set('database.connections.testing', ['driver' => 'sqlite', 'database' => ':memory:', 'prefix' => '']);
$app['config']->set('raccoon_layouts.user_model', User::class);
$app->register(RaccoonLayoutsServiceProvider::class);

Artisan::call('migrate', [
    '--path' => __DIR__ . '/../database/migrations/2024_01_01_000000_create_raccoon_layouts_table.php',
    '--realpath' => true,
]);
Auth::setUser((new User())->forceFill(['id' => 1, 'name' => 'Demo']));

// Implicit key of the legacy instance, as computed by the scripts view (page_key_strategy "url").
$legacyKey = sha1(request()->url());

// ── Parts shared by the two pages (plain text: never compiled by Blade) ──────

$head = <<<'HTML'
<meta charset="UTF-8">
<meta name="csrf-token" content="demo-token">
<link rel="stylesheet" href="../../raccoon-tables/styles/raccoon-tables.css">
<style>
  body { font-family: system-ui, sans-serif; background: #f4f6f9; margin: 24px; font-size: 13px; }
  h1 { font-size: 18px; } h2 { font-size: 14px; }
  section { margin-bottom: 24px; }
  .grid-box { background: #fff; }
  .raccoon-layouts__wrapper { display: flex; gap: 8px; margin-bottom: 8px; align-items: flex-start; }
  .raccoon-layouts__select { min-width: 260px; padding: 4px; }
  .raccoon-layouts__menu-container { position: relative; }
  .raccoon-layouts__menu { position: absolute; z-index: 100; margin: 2px 0 0; padding: 4px 0; list-style: none;
    background: #fff; border: 1px solid #d0d7de; border-radius: 4px; min-width: 180px; }
  .raccoon-layouts__menu-item { padding: 5px 12px; cursor: pointer; }
  .raccoon-layouts__menu-item:hover { background: #f0f4ff; }
  .raccoon-layouts__menu-item[aria-disabled="true"] { color: #aaa; cursor: default; }
  .raccoon-layouts__menu-item--danger { color: #c0392b; }
  .raccoon-layouts__menu-divider { border-top: 1px solid #d0d7de; margin: 4px 0; }
  [hidden] { display: none !important; }
  #demo-log { background: #fff; border: 1px solid #d0d7de; padding: 8px; min-height: 40px; white-space: pre-wrap; }
</style>
HTML;

// Shim, demo log, grids. __SEEDS__ is replaced with the page keys to seed.
$shim = <<<'HTML'
<script>
function demoLog(text) {
  console.log('[demo] ' + text);
  var log = document.getElementById('demo-log');
  if (log) log.textContent += text + '\n';
}

// In-memory imitation of the package routes. The current user is 1.
(function () {
  var USER = 1;
  var nextId = 1;
  var rows = [];
  window.__rlRows = rows;
  window.__rlFetchLog = [];

  function add(userId, key, name, data, isPublic) {
    var row = { id: nextId++, user_id: userId, page_key: key, name: name,
      layout_data: data, is_public: !!isPublic, is_default: false };
    rows.push(row);
    return row;
  }

  // One public layout of another user per key: copy is enabled, the owner actions are not.
  __SEEDS__.forEach(function (key) {
    add(2, key, 'Vista condivisa (utente 2)', {
      columns: [{ id: 'id', hidden: true }, { id: 'name', hidden: false, width: 320 }],
      sort: [{ columnId: 'name', dir: 'DESC' }],
      pagination: { page: 1, pageSize: 10 }
    }, true);
  });

  function copyOf(value) { return JSON.parse(JSON.stringify(value)); }

  function present(row) {
    var out = copyOf(row);
    delete out.page_key;
    out.is_owner = row.user_id === USER;
    return out;
  }

  function reply(status, body) {
    return new Response(JSON.stringify(body), { status: status, headers: { 'Content-Type': 'application/json' } });
  }

  function invalid(field, message) {
    var errors = {};
    errors[field] = [message];
    return reply(422, { message: message, errors: errors });
  }

  function taken(key, name, ignoreId) {
    return rows.some(function (r) {
      return r.user_id === USER && r.page_key === key && r.name === name && r.id !== ignoreId;
    });
  }

  // Name rules of v2 requests; returns a 422 response or null.
  function checkName(key, name, ignoreId) {
    if (!name) return invalid('name', 'The name field is required.');
    if (taken(key, name, ignoreId)) return invalid('name', 'The name has already been taken.');
    return null;
  }

  function handle(method, path, v2, body) {
    var match = path.match(/\/raccoon-layouts\/page\/([^\/]*)$/);
    if (match && method === 'GET') {
      var key = decodeURIComponent(match[1]);
      var list = rows.filter(function (r) { return r.page_key === key && (r.user_id === USER || r.is_public); })
        .sort(function (a, b) { return a.name.localeCompare(b.name); })
        .map(present);
      return reply(200, v2 ? { data: list, meta: { can_publish: true } } : list);
    }

    if (/\/raccoon-layouts\/store$/.test(path) && method === 'POST') {
      var name = v2 ? String(body.name || '').trim() : body.name;
      var error = v2 ? checkName(body.page_key, name) : null;
      if (error) return error;
      return reply(201, present(add(USER, body.page_key, name, body.layout_data, body.is_public)));
    }

    match = path.match(/\/raccoon-layouts\/(\d+)(\/default|\/copy)?$/);
    if (!match) return reply(404, { message: 'Not found' });

    var id = Number(match[1]);
    var action = match[2] || '';
    var row = rows.filter(function (r) { return r.id === id; })[0];
    // Only copy works on other users' public layouts.
    if (!row || (row.user_id !== USER && !(action === '/copy' && row.is_public))) {
      return reply(404, { message: 'Not found' });
    }

    if (action === '/copy' && method === 'POST') {
      var base = (v2 ? 'Copy of ' : 'Copia di ') + row.name;
      var copyName = base;
      for (var n = 2; v2 && taken(row.page_key, copyName); n++) copyName = base + ' (' + n + ')';
      return reply(201, present(add(USER, row.page_key, copyName, copyOf(row.layout_data), false)));
    }

    if (action === '/default' && method === 'POST') {
      rows.forEach(function (r) {
        if (r.user_id === USER && r.page_key === row.page_key) r.is_default = r.id === id;
      });
      return reply(200, present(row));
    }

    if (!action && method === 'PUT') {
      if (v2 && body.name !== undefined) {
        body.name = String(body.name).trim();
        var nameError = checkName(row.page_key, body.name, id);
        if (nameError) return nameError;
      }
      ['name', 'layout_data', 'is_public'].forEach(function (field) {
        if (body[field] !== undefined) row[field] = body[field];
      });
      return reply(200, present(row));
    }

    if (!action && method === 'DELETE') {
      rows.splice(rows.indexOf(row), 1);
      return reply(200, { message: 'Deleted' });
    }

    return reply(405, { message: 'Method not allowed' });
  }

  window.fetch = function (url, options) {
    options = options || {};
    var method = (options.method || 'GET').toUpperCase();
    var v2 = !!options.headers && options.headers['X-Raccoon-Layouts'] === '2';
    var body = options.body ? JSON.parse(options.body) : {};
    var response = handle(method, String(url).split('?')[0], v2, body);
    window.__rlFetchLog.push({ method: method, url: String(url), v2: v2, status: response.status });
    demoLog('fetch ' + (v2 ? 'v2' : 'v1') + ' ' + method + ' ' + url + ' -> ' + response.status);
    return Promise.resolve(response);
  };
})();
</script>
<script src="../../raccoon-tables/dist/raccoon-tables.iife.js"></script>
<script>
function demoGrid(selector, columns, data) {
  var grid = new RaccoonTables.RaccoonGrid({
    columns: columns,
    data: data,
    height: 260,
    filterBar: true,
    pagination: { enabled: true, pageSize: 25, pageSizeOptions: [10, 25, 50] },
    columnResize: true,
    columnDrag: true,
    columnHide: true
  });
  grid.render(selector);
  return grid;
}

function demoColumns(labels) {
  return Object.keys(labels).map(function (id) {
    return { id: id, index: id, text: labels[id], type: id === 'id' || id === 'amount' ? 'number' : 'string', width: 160 };
  });
}

function demoData() {
  var cities = ['Milano', 'Roma', 'Torino', 'Napoli', 'Firenze'];
  return Array.from({ length: 60 }, function (_, i) {
    return { id: i + 1, name: 'Riga ' + (i + 1), city: cities[i % cities.length], amount: (i * 37) % 1000 };
  });
}
</script>
HTML;

// ── Pages (Blade templates; __HEAD__ and __SHIM__ are filled after rendering) ─

$index = <<<'BLADE'
<!DOCTYPE html>
<html lang="en">
<head>
<title>laraccoon-layouts demo</title>
__HEAD__
</head>
<body>
<h1>Due griglie, due istanze</h1>
<p>
  Testo restituito dalla prompt simulata: <input id="demo-prompt" value="Vista 1">
  <label><input type="checkbox" id="demo-confirm" checked> la confirm simulata risponde si</label>
</p>
__SHIM__
@raccoonLayoutsScripts
@raccoonLayoutsScripts

<section>
  <h2>A: demo.ordini (auto-attach)</h2>
  @raccoonLayoutsDropdown(['key' => 'demo.ordini', 'grid' => 'gridA', 'id' => 'dropdown-a'])
  <div id="grid-a" class="grid-box"></div>
</section>

<section>
  <h2>B: demo.clienti (attach manuale)</h2>
  @raccoonLayoutsDropdown(['key' => 'demo.clienti', 'id' => 'dropdown-b'])
  <div id="grid-b" class="grid-box"></div>
</section>

<h2>Log</h2>
<div id="demo-log"></div>

<script>
RaccoonLayouts.configure({ ui: {
  prompt: function (o) {
    var value = document.getElementById('demo-prompt').value;
    demoLog('ui.prompt "' + o.title + '" -> "' + value + '"');
    return value;
  },
  confirm: function (o) {
    var ok = document.getElementById('demo-confirm').checked;
    demoLog('ui.confirm "' + o.message + '" -> ' + ok);
    return ok;
  },
  notify: function (o) { demoLog('ui.notify [' + o.type + '] ' + o.message); }
} });

var gridA = demoGrid('#grid-a', demoColumns({ id: 'Ordine', name: 'Descrizione', city: 'Destinazione', amount: 'Importo' }), demoData());
var gridB = demoGrid('#grid-b', demoColumns({ id: 'Codice', name: 'Cliente', city: 'Sede', amount: 'Fido' }), demoData());
var instanceB = RaccoonLayouts.attach(gridB, { key: 'demo.clienti', container: '#dropdown-b' });
</script>
</body>
</html>
BLADE;

$legacy = <<<'BLADE'
<!DOCTYPE html>
<html lang="en">
<head>
<title>laraccoon-layouts demo legacy</title>
__HEAD__
</head>
<body>
<h1>Pagina 1.0.x più una griglia attach</h1>
<p>I dialog del browser sono simulati; per usare quelli veri aggiungere ?native all'indirizzo.</p>
<p>
  Testo restituito da prompt: <input id="demo-prompt" value="Vista 1">
  <label><input type="checkbox" id="demo-confirm" checked> confirm risponde si</label>
</p>
<script>
if (location.search.indexOf('native') === -1) {
  window.prompt = function (label) {
    var value = document.getElementById('demo-prompt').value;
    demoLog('prompt "' + label + '" -> "' + value + '"');
    return value;
  };
  window.confirm = function (message) {
    var ok = document.getElementById('demo-confirm').checked;
    demoLog('confirm "' + message + '" -> ' + ok);
    return ok;
  };
  window.alert = function (message) { demoLog('alert ' + message); };
}
</script>
__SHIM__
@raccoonLayoutsScripts

<section>
  <h2>A: API globale 1.0.x</h2>
  @raccoonLayoutsDropdown
  <div id="grid-a" class="grid-box"></div>
</section>

<section>
  <h2>B: demo.clienti (attach)</h2>
  @raccoonLayoutsDropdown(['key' => 'demo.clienti', 'grid' => 'gridB', 'id' => 'dropdown-b'])
  <div id="grid-b" class="grid-box"></div>
</section>

<h2>Log</h2>
<div id="demo-log"></div>

<script>
var gridA = demoGrid('#grid-a', demoColumns({ id: 'Ordine', name: 'Descrizione', city: 'Destinazione', amount: 'Importo' }), demoData());
var gridB = demoGrid('#grid-b', demoColumns({ id: 'Codice', name: 'Cliente', city: 'Sede', amount: 'Fido' }), demoData());

var initialLayoutA = JSON.stringify(gridA.getLayout());
function getLayout() { return gridA.getLayout(); }
function setLayout(layout) { gridA.setLayout(layout); }
function resetLayout() { gridA.setLayout(JSON.parse(initialLayoutA)); }
</script>
</body>
</html>
BLADE;

$pages = [
    'index.html' => [$index, ['demo.ordini', 'demo.clienti'], ['data-raccoon-layouts-key="demo.ordini"', 'data-raccoon-layouts-key="demo.clienti"']],
    'legacy.html' => [$legacy, [$legacyKey, 'demo.clienti'], ['id="raccoon-layouts-select"', 'data-raccoon-layouts-key="demo.clienti"']],
];

foreach ($pages as $file => [$template, $seeds, $expected]) {
    $html = strtr(Blade::render($template, [], true), [
        '__HEAD__' => $head,
        '__SHIM__' => str_replace('__SEEDS__', json_encode($seeds), $shim),
    ]);

    foreach (array_merge($expected, ['window.RaccoonLayouts = api', 'window.fetch = function']) as $needle) {
        if (! str_contains($html, $needle)) {
            fwrite(STDERR, "$file: missing \"$needle\"" . PHP_EOL);
            exit(1);
        }
    }

    file_put_contents(__DIR__ . '/' . $file, $html);
    echo 'Written ' . __DIR__ . DIRECTORY_SEPARATOR . $file . PHP_EOL;
}
