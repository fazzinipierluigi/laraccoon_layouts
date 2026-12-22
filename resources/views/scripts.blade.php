@php
    // Implicit key of the legacy (1.0.x) instance, computed as in 1.0.x.
    $strategy = config('raccoon_layouts.page_key_strategy', 'url');
    if ($strategy === 'route_name') {
        $rawKey = request()->route()?->getName() ?? request()->path();
    } else {
        $rawKey = request()->url();
    }
    $pageKey = sha1($rawKey);

    // endpoints() is root relative: prefix the base path of apps installed in a subdirectory.
    $baseUrl = request()->getBaseUrl();
    $endpoints = array_map(
        fn ($url) => $baseUrl . $url,
        \Fazzinipierluigi\LaraccoonLayouts\RaccoonLayouts::endpoints()
    );

    $legacyLocale = config('raccoon_layouts.locale') ?? \Fazzinipierluigi\LaraccoonLayouts\RaccoonLayouts::locale();

    $serverDefaultLayout = null;
    if (auth()->check()) {
        $def = \Fazzinipierluigi\LaraccoonLayouts\Models\DatagridLayout::where('user_id', auth()->id())
            ->where('page_key', $pageKey)
            ->where('is_default', true)
            ->first(['layout_data']);
        if ($def) {
            $serverDefaultLayout = $def->layout_data;
        }
    }

    $rlJson = fn ($value) => json_encode($value, JSON_HEX_TAG | JSON_HEX_APOS | JSON_HEX_AMP | JSON_HEX_QUOT);
@endphp
<script>
(function () {
    // Emitted once per page: rendering the scripts directive twice must not redefine anything.
    if (window.RaccoonLayouts && window.RaccoonLayouts.__v2) return;

    var ENDPOINTS = {!! $rlJson($endpoints) !!};
    var MESSAGES = {!! $rlJson((object) \Fazzinipierluigi\LaraccoonLayouts\RaccoonLayouts::messages(\Fazzinipierluigi\LaraccoonLayouts\RaccoonLayouts::locale())) !!};
    var ALL_MESSAGES = {!! $rlJson(\Fazzinipierluigi\LaraccoonLayouts\RaccoonLayouts::allMessages()) !!};
    var LEGACY_PAGE_KEY = {!! $rlJson($pageKey) !!};
    var LEGACY_LOCALE = {!! $rlJson($legacyLocale) !!};
    var SERVER_DEFAULT_LAYOUT = {!! $rlJson($serverDefaultLayout) !!};

    var KEY_PATTERN = /^[A-Za-z0-9._:-]{1,40}$/;
    var EVENT_PREFIX = 'raccoon-layouts:';

    function metaCsrfToken() {
        return (document.querySelector('meta[name="csrf-token"]') || {}).content || '';
    }

    function noop() {}

    function clone(value) {
        return value === undefined ? undefined : JSON.parse(JSON.stringify(value));
    }

    // ── Instances (RaccoonLayouts.attach) ────────────────────────────────────

    // Global defaults, changed by RaccoonLayouts.configure().
    var settings = {
        endpoints: Object.assign({}, ENDPOINTS),
        ui: {},
        i18n: {},
        csrfToken: null
    };

    var defaultUi = {
        prompt: function (o) { return window.prompt(o.label, o.value || ''); },
        confirm: function (o) { return window.confirm(o.message); },
        notify: function (o) { if (o.type === 'error') window.alert(o.message); }
    };

    function apiRequest(method, url, body) {
        var opts = {
            method: method,
            credentials: 'same-origin',
            headers: {
                'Content-Type': 'application/json',
                'Accept': 'application/json',
                'X-CSRF-TOKEN': settings.csrfToken || metaCsrfToken(),
                'X-Raccoon-Layouts': '2'
            }
        };
        if (body !== undefined) {
            opts.body = JSON.stringify(body);
        }
        return fetch(url, opts).then(function (r) {
            return r.text().then(function (text) {
                var data = null;
                try { data = text ? JSON.parse(text) : null; } catch (e) { data = null; }
                if (!r.ok) {
                    var err = new Error('HTTP ' + r.status);
                    err.status = r.status;
                    err.body = data;
                    throw err;
                }
                return data;
            });
        });
    }

    // First Laravel validation message of a 422 body.
    function firstError(body) {
        if (body && body.errors) {
            for (var field in body.errors) {
                if (Object.prototype.hasOwnProperty.call(body.errors, field)) {
                    var messages = body.errors[field];
                    return Array.isArray(messages) ? messages[0] : String(messages);
                }
            }
        }
        return body && body.message ? body.message : null;
    }

    function Instance(grid, options) {
        this.key = options.key;
        this.grid = grid;
        this.layouts = [];
        this.selectedId = null;
        this.canPublish = false;
        this.container = null;
        this._options = options;
        this._autoloadDefault = options.autoloadDefault !== false;
        this._refreshed = false;
        this._listeners = {};
        this._teardown = [];
        this._initial = clone(grid.getLayout());
    }

    Instance.prototype.t = function (key) {
        if (Object.prototype.hasOwnProperty.call(settings.i18n, key)) return settings.i18n[key];
        return Object.prototype.hasOwnProperty.call(MESSAGES, key) ? MESSAGES[key] : key;
    };

    Instance.prototype.on = function (name, fn) {
        (this._listeners[name] = this._listeners[name] || []).push(fn);
        return this;
    };

    Instance.prototype.off = function (name, fn) {
        if (!this._listeners[name]) return this;
        this._listeners[name] = fn
            ? this._listeners[name].filter(function (f) { return f !== fn; })
            : [];
        return this;
    };

    // Stops the instance: in-flight requests no longer touch the grid, emit events or notify.
    Instance.prototype.detach = function () {
        this._detached = true;
        this._teardown.splice(0).forEach(function (fn) {
            try { fn(); } catch (e) { console.error(e); }
        });
        this._listeners = {};
        this.container = null;
    };

    // Callbacks registered with on(), then a bubbling CustomEvent on the container: never on document.
    Instance.prototype._emit = function (name, data) {
        if (this._detached) return;
        var detail = { instance: this, key: this.key, data: data };
        (this._listeners[name] || []).slice().forEach(function (fn) {
            try { fn(detail); } catch (e) { console.error(e); }
        });
        if (this.container && typeof CustomEvent === 'function') {
            this.container.dispatchEvent(new CustomEvent(EVENT_PREFIX + name, { bubbles: true, detail: detail }));
        }
    };

    // UI callback: attach() options > configure() > browser dialogs. The result may be a Promise.
    Instance.prototype._ui = function (name, arg) {
        var own = this._options.ui || {};
        var fn = own[name] || settings.ui[name] || defaultUi[name];
        try {
            return Promise.resolve(fn(arg));
        } catch (e) {
            return Promise.reject(e);
        }
    };

    Instance.prototype._url = function (name, id) {
        return settings.endpoints[name]
            .replace('__KEY__', encodeURIComponent(this.key))
            .replace('__ID__', encodeURIComponent(id));
    };

    Instance.prototype._find = function (id) {
        for (var i = 0; i < this.layouts.length; i++) {
            if (this.layouts[i].id == id) return this.layouts[i];
        }
        return null;
    };

    Instance.prototype._replace = function (layout) {
        for (var i = 0; i < this.layouts.length; i++) {
            if (this.layouts[i].id == layout.id) {
                this.layouts[i] = layout;
                return;
            }
        }
        this.layouts.push(layout);
    };

    // Error path of every action: notify + "error" event + rejected Promise.
    Instance.prototype._fail = function (err, textKey, action) {
        var message;
        if (err && err.status === 422) {
            message = firstError(err.body) || this.t('errValidation');
        } else if (err && err.status === 403) {
            message = this.t('errForbidden');
        } else {
            message = this.t(textKey);
            var reason = (err && err.body && err.body.message) || (err && err.message) || '';
            // Texts like "Error saving: " expect the reason after them.
            message = /:\s*$/.test(message) && reason ? message + reason : message.replace(/[\s:]+$/, '');
        }

        var error = new Error(message);
        error.status = err && err.status;
        error.body = err && err.body;
        error.cause = err;

        if (!this._detached) {
            this._ui('notify', { type: 'error', message: message, action: action })['catch'](noop);
        }
        this._emit('error', { action: action, message: message, error: err });

        return Promise.reject(error);
    };

    Instance.prototype.refresh = function () {
        var self = this;
        return apiRequest('GET', this._url('index')).then(function (res) {
            if (self._detached) return self.layouts;
            self.layouts = (res && Array.isArray(res.data)) ? res.data : [];
            self.canPublish = !!(res && res.meta && res.meta.can_publish);
            if (self.selectedId !== null && !self._find(self.selectedId)) {
                self.selectedId = null;
            }
            var first = !self._refreshed;
            self._refreshed = true;
            self._emit('loaded', self.layouts);

            if (first && self._autoloadDefault && self.selectedId === null) {
                var def = self.layouts.filter(function (l) { return l.is_default && l.is_owner; })[0];
                if (def) {
                    return self.load(def.id).then(function () { return self.layouts; });
                }
            }
            return self.layouts;
        }, function (err) {
            return self._fail(err, 'errLoad', 'refresh');
        });
    };

    Instance.prototype.load = function (id) {
        var layout = this._find(id);
        if (this._detached || !layout || !layout.layout_data) {
            return this._fail(null, 'errLoad', 'load');
        }
        try {
            this.grid.setLayout(clone(layout.layout_data));
        } catch (e) {
            return this._fail(e, 'errLoad', 'load');
        }
        this.selectedId = String(layout.id);
        this._emit('selected', layout);
        return Promise.resolve(layout);
    };

    Instance.prototype.reset = function () {
        try {
            if (typeof this.grid.resetLayout === 'function') {
                this.grid.resetLayout();
            } else {
                this.grid.setLayout(clone(this._initial));
            }
        } catch (e) {
            return this._fail(e, 'errLoad', 'reset');
        }
        this.selectedId = null;
        this._emit('selected', null);
        return Promise.resolve(null);
    };

    Instance.prototype._update = function (id, body, event, textKey, action) {
        var self = this;
        return apiRequest('PUT', this._url('update', id), body).then(function (layout) {
            self._replace(layout);
            self._emit(event, layout);
            return layout;
        }, function (err) {
            return self._fail(err, textKey, action);
        });
    };

    Instance.prototype.save = function (id) {
        var data;
        try {
            data = this.grid.getLayout();
        } catch (e) {
            return this._fail(e, 'errSave', 'save');
        }
        return this._update(id, { layout_data: data }, 'saved', 'errSave', 'save');
    };

    Instance.prototype.rename = function (id, name) {
        return this._update(id, { name: name }, 'renamed', 'errRename', 'rename');
    };

    Instance.prototype.setPublic = function (id, isPublic) {
        return this._update(id, { is_public: !!isPublic }, 'visibility-changed', 'errSave', 'setPublic');
    };

    Instance.prototype.saveAs = function (name, isPublic) {
        var self = this;
        var data;
        try {
            data = this.grid.getLayout();
        } catch (e) {
            return this._fail(e, 'errSave', 'saveAs');
        }
        return apiRequest('POST', this._url('store'), {
            name: name,
            page_key: this.key,
            layout_data: data,
            is_public: !!isPublic
        }).then(function (layout) {
            self._replace(layout);
            // The grid already shows the new layout.
            self.selectedId = String(layout.id);
            self._emit('saved-as', layout);
            return layout;
        }, function (err) {
            return self._fail(err, 'errSave', 'saveAs');
        });
    };

    Instance.prototype.copy = function (id) {
        var self = this;
        return apiRequest('POST', this._url('copy', id)).then(function (layout) {
            self._replace(layout);
            self._emit('copied', layout);
            return layout;
        }, function (err) {
            return self._fail(err, 'errCopy', 'copy');
        });
    };

    Instance.prototype.setDefault = function (id) {
        var self = this;
        return apiRequest('POST', this._url('default', id)).then(function (layout) {
            // Only the user's own layouts: others' public layouts keep their owner's flag.
            self.layouts.forEach(function (l) {
                if (l.is_owner) l.is_default = (l.id == id);
            });
            self._replace(layout);
            self._emit('default-set', layout);
            return layout;
        }, function (err) {
            return self._fail(err, 'errDefault', 'setDefault');
        });
    };

    Instance.prototype['delete'] = function (id) {
        var self = this;
        return apiRequest('DELETE', this._url('destroy', id)).then(function () {
            self.layouts = self.layouts.filter(function (l) { return l.id != id; });
            if (self.selectedId == id) self.selectedId = null;
            self._emit('deleted', { id: id });
            return { id: id };
        }, function (err) {
            return self._fail(err, 'errDelete', 'delete');
        });
    };

    // Interactive actions, through the replaceable UI: they resolve to null when cancelled.

    Instance.prototype.promptSaveAs = function () {
        var self = this;
        return this._ui('prompt', { title: this.t('titleSaveAs'), label: this.t('promptSaveAs'), value: '' })
            .then(function (name) {
                name = name == null ? '' : String(name).trim();
                return name ? self.saveAs(name) : null;
            });
    };

    Instance.prototype.promptRename = function (id) {
        var self = this;
        var layout = this._find(id);
        var current = layout ? layout.name : '';
        return this._ui('prompt', { title: this.t('titleRename'), label: this.t('promptRename'), value: current })
            .then(function (name) {
                name = name == null ? '' : String(name).trim();
                return name && name !== current ? self.rename(id, name) : null;
            });
    };

    Instance.prototype.confirmDelete = function (id) {
        var self = this;
        return this._ui('confirm', { title: this.t('titleDelete'), message: this.t('confirmDelete'), danger: true })
            .then(function (ok) {
                return ok ? self['delete'](id) : null;
            });
    };

    Instance.prototype.togglePublic = function (id) {
        var layout = this._find(id);
        if (!layout) return this._fail(null, 'errLoad', 'togglePublic');
        return this.setPublic(id, !layout.is_public);
    };

    function resolveContainer(container) {
        if (!container) return null;
        if (typeof container === 'string') {
            var el = document.querySelector(container);
            if (!el) throw new Error('[raccoon-layouts] attach(): container "' + container + '" not found');
            return el;
        }
        return container;
    }

    // ── Legacy instance (1.0.x, deprecated) ──────────────────────────────────
    // Same properties, methods, routes, requests and document events as 1.0.x.

    var _config = window.RaccoonLayoutsConfig || {};
    var pageKey = _config.pageKey || LEGACY_PAGE_KEY;
    var csrfToken = metaCsrfToken();

    var routes = Object.assign({
        byPage:     ENDPOINTS.index.replace('__KEY__', ''),
        store:      ENDPOINTS.store,
        update:     ENDPOINTS.update.replace('__ID__', ''),
        destroy:    ENDPOINTS.destroy.replace('__ID__', ''),
        setDefault: function (id) { return ENDPOINTS['default'].replace('__ID__', id); },
        copy:       function (id) { return ENDPOINTS.copy.replace('__ID__', id); }
    }, _config.routes || {});

    var warned = false;
    function deprecated() {
        if (warned) return;
        warned = true;
        if (window.console && console.warn) {
            console.warn('[raccoon-layouts] The global API is deprecated: use RaccoonLayouts.attach()');
        }
    }

    function request(method, url, body) {
        var opts = {
            method: method,
            credentials: 'same-origin',
            headers: {
                'Content-Type': 'application/json',
                'X-CSRF-TOKEN': csrfToken,
                'Accept': 'application/json'
            }
        };
        if (body !== undefined) {
            opts.body = JSON.stringify(body);
        }
        return fetch(url, opts).then(function (r) {
            if (!r.ok) return r.json().then(function(e) { return Promise.reject(e); });
            return r.json();
        });
    }

    var api = {
        _layouts:            [],
        _pageKey:            pageKey,
        _locale:             _config.locale || LEGACY_LOCALE,
        _i18n:               Object.assign({}, ALL_MESSAGES, _config.i18n || {}),
        _serverDefaultLayout: SERVER_DEFAULT_LAYOUT,

        // t() and setLocale() do not warn: the package's own legacy dropdown calls t() on every page.
        t: function (key) {
            var locale = this._locale;
            var dict = this._i18n[locale] || this._i18n['en'] || {};
            return Object.prototype.hasOwnProperty.call(dict, key) ? dict[key] : key;
        },

        setLocale: function (locale) {
            this._locale = locale;
            this._dispatchEvent('raccoon-layouts:locale-changed', { locale: locale });
        },

        load: function (id) {
            deprecated();
            var layout = this._layouts.find(function(l) { return l.id == id; });
            if (layout && layout.layout_data) {
                if (typeof setLayout === 'function') setLayout(layout.layout_data);
                return Promise.resolve(layout);
            }
            return Promise.reject(new Error(this.t('errLoad')));
        },

        save: function (id) {
            deprecated();
            var self = this;
            if (typeof getLayout !== 'function') {
                return Promise.reject(new Error('getLayout not available'));
            }
            return request('PUT', routes.update + id, { layout_data: getLayout() })
                .then(function (layout) {
                    var idx = self._layouts.findIndex(function(l) { return l.id == id; });
                    if (idx !== -1) self._layouts[idx] = layout;
                    self._dispatchEvent('raccoon-layouts:saved', layout);
                    return layout;
                });
        },

        saveAs: function (name, isPublic) {
            deprecated();
            var self = this;
            if (typeof getLayout !== 'function') {
                return Promise.reject(new Error('getLayout not available'));
            }
            return request('POST', routes.store, {
                name:        name,
                page_key:    pageKey,
                layout_data: getLayout(),
                is_public:   isPublic || false
            }).then(function (layout) {
                self._layouts.push(layout);
                self._dispatchEvent('raccoon-layouts:saved-as', layout);
                return layout;
            });
        },

        rename: function (id, name) {
            deprecated();
            var self = this;
            return request('PUT', routes.update + id, { name: name })
                .then(function (layout) {
                    var idx = self._layouts.findIndex(function(l) { return l.id == id; });
                    if (idx !== -1) self._layouts[idx] = layout;
                    self._dispatchEvent('raccoon-layouts:renamed', layout);
                    return layout;
                });
        },

        delete: function (id) {
            deprecated();
            var self = this;
            return request('DELETE', routes.destroy + id)
                .then(function () {
                    self._layouts = self._layouts.filter(function(l) { return l.id != id; });
                    self._dispatchEvent('raccoon-layouts:deleted', { id: id });
                });
        },

        setDefault: function (id) {
            deprecated();
            var self = this;
            var url = typeof routes.setDefault === 'function'
                ? routes.setDefault(id)
                : routes.update + id + '/default';
            return request('POST', url)
                .then(function (layout) {
                    self._layouts.forEach(function(l) { l.is_default = (l.id == id); });
                    self._dispatchEvent('raccoon-layouts:default-set', layout);
                    return layout;
                });
        },

        copy: function (id) {
            deprecated();
            var self = this;
            var url = typeof routes.copy === 'function'
                ? routes.copy(id)
                : routes.update + id + '/copy';
            return request('POST', url)
                .then(function (layout) {
                    self._layouts.push(layout);
                    self._dispatchEvent('raccoon-layouts:copied', layout);
                    return layout;
                });
        },

        _dispatchEvent: function (name, detail) {
            document.dispatchEvent(new CustomEvent(name, { detail: detail }));
        },

        _init: function () {
            var self = this;
            request('GET', routes.byPage + pageKey)
                .then(function (layouts) {
                    self._layouts = layouts;
                    self._dispatchEvent('raccoon-layouts:loaded', layouts);
                })
                .catch(function (err) {
                    console.warn('RaccoonLayouts: could not load layouts', err);
                });
        }
    };

    // ── Public API ───────────────────────────────────────────────────────────

    api.__v2 = true;

    api.configure = function (options) {
        options = options || {};
        if (options.endpoints) Object.assign(settings.endpoints, options.endpoints);
        if (options.ui) Object.assign(settings.ui, options.ui);
        if (options.i18n) Object.assign(settings.i18n, options.i18n);
        if (options.csrfToken) settings.csrfToken = options.csrfToken;
    };

    api.attach = function (grid, options) {
        options = options || {};
        if (typeof options.key !== 'string' || !KEY_PATTERN.test(options.key)) {
            throw new Error('[raccoon-layouts] attach(): "key" is required and must match ' + KEY_PATTERN);
        }
        if (!grid || typeof grid.getLayout !== 'function' || typeof grid.setLayout !== 'function') {
            throw new Error('[raccoon-layouts] attach(): the grid must provide getLayout() and setLayout()');
        }

        var instance = new Instance(grid, options);
        instance.container = resolveContainer(options.container);

        // View binding on the container (data-rl hooks), defined by the view layer when present.
        if (instance.container && typeof api._bindView === 'function') {
            api._bindView(instance, instance.container);
        }

        // Failures already reach notify() and the "error" event.
        instance.refresh()['catch'](noop);

        return instance;
    };

    // ── View binding (data-rl hooks) ─────────────────────────────────────────
    // Works only through [data-rl="…"] inside the container: any markup with the same hooks is bound.

    var OWNER_ITEMS = ['item-save', 'item-rename', 'item-set-default', 'item-toggle-public', 'item-delete'];
    var VIEW_EVENTS = ['loaded', 'selected', 'saved', 'saved-as', 'renamed', 'copied', 'default-set', 'visibility-changed', 'deleted'];

    api._bindView = function (instance, el) {
        function hook(name) { return el.querySelector('[data-rl="' + name + '"]'); }
        function listen(target, type, fn) {
            target.addEventListener(type, fn);
            instance._teardown.push(function () { target.removeEventListener(type, fn); });
        }
        function selected() {
            return instance.selectedId === null ? null : instance._find(instance.selectedId);
        }

        var select = hook('select');
        var trigger = hook('menu-trigger');
        var menu = hook('menu');

        function renderSelect() {
            if (!select || String(select.tagName).toUpperCase() !== 'SELECT') return;
            while (select.options.length) select.remove(0);
            var placeholder = document.createElement('option');
            placeholder.value = '';
            placeholder.textContent = instance.t('placeholder');
            placeholder.className = 'raccoon-layouts__option raccoon-layouts__option--placeholder';
            select.appendChild(placeholder);
            instance.layouts.forEach(function (layout) {
                var opt = document.createElement('option');
                opt.value = String(layout.id);
                opt.textContent = layout.name;
                opt.className = 'raccoon-layouts__option';
                opt.setAttribute('data-is-public', layout.is_public ? '1' : '0');
                opt.setAttribute('data-is-default', layout.is_default ? '1' : '0');
                select.appendChild(opt);
            });
            select.value = instance.selectedId === null ? '' : String(instance.selectedId);
        }

        function renderItems() {
            var layout = selected();
            var owner = !!(layout && layout.is_owner);
            OWNER_ITEMS.forEach(function (name) {
                var item = hook(name);
                if (item) item.setAttribute('aria-disabled', owner ? 'false' : 'true');
            });
            var copy = hook('item-copy');
            if (copy) copy.setAttribute('aria-disabled', layout ? 'false' : 'true');

            var toggle = hook('item-toggle-public');
            if (toggle) {
                var isPublic = !!(layout && layout.is_public);
                var label = toggle.querySelector('[data-rl-label]') || toggle;
                label.textContent = instance.t(isPublic ? 'makePrivate' : 'makePublic');
                toggle.hidden = !instance.canPublish && !isPublic;
            }
        }

        function render() {
            renderSelect();
            renderItems();
        }

        VIEW_EVENTS.forEach(function (name) { instance.on(name, render); });

        if (select) {
            listen(select, 'change', function () {
                var id = select.value;
                (id ? instance.load(id) : instance.reset())['catch'](noop);
            });
        }

        // Menu: only with a trigger hook (a Tabler view with data-bs-toggle leaves it to Bootstrap).
        function closeMenu() {
            if (!trigger || !menu) return;
            menu.hidden = true;
            trigger.setAttribute('aria-expanded', 'false');
        }
        if (trigger && menu) {
            closeMenu();
            listen(trigger, 'click', function () {
                menu.hidden = !menu.hidden;
                trigger.setAttribute('aria-expanded', menu.hidden ? 'false' : 'true');
            });
            // No stopPropagation on the trigger: a click in another dropdown closes this menu.
            listen(document, 'click', function (e) {
                if (!el.contains(e.target)) closeMenu();
            });
            listen(document, 'keydown', function (e) {
                if (e.key === 'Escape') closeMenu();
            });
        }

        function onItem(name, action, needsSelection) {
            var item = hook(name);
            if (!item) return;
            listen(item, 'click', function (e) {
                if (e && e.preventDefault) e.preventDefault();
                if (item.getAttribute('aria-disabled') === 'true') return;
                var id = instance.selectedId;
                if (needsSelection && id === null) return;
                closeMenu();
                var result = action(id);
                if (result && typeof result['catch'] === 'function') result['catch'](noop);
            });
        }

        onItem('item-save', function (id) { return instance.save(id); }, true);
        onItem('item-save-as', function () { return instance.promptSaveAs(); }, false);
        onItem('item-rename', function (id) { return instance.promptRename(id); }, true);
        onItem('item-copy', function (id) { return instance.copy(id); }, true);
        onItem('item-set-default', function (id) { return instance.setDefault(id); }, true);
        onItem('item-toggle-public', function (id) { return instance.togglePublic(id); }, true);
        onItem('item-delete', function (id) { return instance.confirmDelete(id); }, true);

        // Marks the container as attached (auto-attach skips it).
        el.__raccoonLayouts = instance;
        instance._teardown.push(function () {
            if (el.__raccoonLayouts === instance) delete el.__raccoonLayouts;
        });

        render();
    };

    // Dropdowns with data-raccoon-layouts-grid: attach(window[grid], { key, container }).
    function autoAttach() {
        Array.prototype.forEach.call(document.querySelectorAll('[data-raccoon-layouts-grid]'), function (el) {
            if (el.__raccoonLayouts) return;
            var name = el.getAttribute('data-raccoon-layouts-grid');
            var grid = window[name];
            if (!grid) {
                console.warn('[raccoon-layouts] grid "' + name + '" not found on window: attach() skipped');
                return;
            }
            try {
                api.attach(grid, { key: el.getAttribute('data-raccoon-layouts-key'), container: el });
            } catch (e) {
                console.error(e);
            }
        });
    }

    window.RaccoonLayouts = api;

    // The legacy instance fetches only on pages that use it: legacy markup or global grid functions.
    document.addEventListener('DOMContentLoaded', function () {
        if (document.getElementById('raccoon-layouts-select')
            || typeof getLayout === 'function'
            || typeof setLayout === 'function'
            || window.RaccoonLayoutsConfig) {
            window.RaccoonLayouts._init();
        }
    });

    if (document.readyState === 'loading') {
        document.addEventListener('DOMContentLoaded', autoAttach);
    } else {
        autoAttach();
    }
})();
</script>
