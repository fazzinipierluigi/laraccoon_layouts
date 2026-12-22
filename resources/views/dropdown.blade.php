{{--
    Layout dropdown for one grid (RaccoonLayouts.attach). Publishable: vendor:publish --tag=raccoon-layouts-views.
    Parameters: key (required), class, grid (global JS variable of the grid: auto-attach), id (wrapper id).

    The behaviour is bound by the scripts directive through the data-rl hooks only, not through tags or classes:
    a rewritten view (e.g. Tabler) keeps the hooks it needs and may drop the others. Without data-rl="menu-trigger"
    the menu is left to the view (e.g. Bootstrap data-bs-toggle). In data-rl="item-toggle-public" an element with
    data-rl-label, when present, receives the text instead of the item itself (to keep icons).
    No script here: several dropdowns can share a page.
    Keep the keyless guard below when rewriting this view: views compiled by 1.0.x reach it with no key.
--}}
@php
    $params = $params ?? [];
@endphp
@if(empty($params['key']))
{{-- No key: views compiled by 1.0.x still call this view for keyless dropdowns. Render the legacy markup,
     as the directive does now (its keyless path never renders this view: no recursion). --}}
{!! \Fazzinipierluigi\LaraccoonLayouts\RaccoonLayouts::renderDropdown($params) !!}
@else
@php
    $rlMessages = \Fazzinipierluigi\LaraccoonLayouts\RaccoonLayouts::messages(\Fazzinipierluigi\LaraccoonLayouts\RaccoonLayouts::locale());
    $rlText = fn (string $key) => $rlMessages[$key] ?? $key;
    $rlClass = trim('raccoon-layouts__wrapper ' . ($params['class'] ?? ''));
@endphp
<div class="{{ $rlClass }}" data-raccoon-layouts-key="{{ $params['key'] }}"@if(!empty($params['id'])) id="{{ $params['id'] }}"@endif @if(!empty($params['grid'])) data-raccoon-layouts-grid="{{ $params['grid'] }}"@endif>
    <div class="raccoon-layouts__select-group">
        <select class="raccoon-layouts__select" data-rl="select" aria-label="{{ $rlText('menuBtn') }}">
            <option value="" class="raccoon-layouts__option raccoon-layouts__option--placeholder">{{ $rlText('placeholder') }}</option>
        </select>
    </div>

    <div class="raccoon-layouts__menu-container">
        <button type="button"
                class="raccoon-layouts__btn raccoon-layouts__btn--menu"
                data-rl="menu-trigger"
                aria-haspopup="true"
                aria-expanded="false">
            <span>{{ $rlText('menuBtn') }}</span>
            <span class="raccoon-layouts__menu-arrow" aria-hidden="true">&#9662;</span>
        </button>

        <ul class="raccoon-layouts__menu" data-rl="menu" role="menu" hidden>
            <li class="raccoon-layouts__menu-item raccoon-layouts__menu-item--save raccoon-layouts__menu-item--needs-selection"
                data-rl="item-save" role="menuitem" tabindex="-1" aria-disabled="true">{{ $rlText('save') }}</li>
            <li class="raccoon-layouts__menu-item raccoon-layouts__menu-item--save-as"
                data-rl="item-save-as" role="menuitem" tabindex="-1">{{ $rlText('saveAs') }}</li>
            <li class="raccoon-layouts__menu-item raccoon-layouts__menu-item--rename raccoon-layouts__menu-item--needs-selection"
                data-rl="item-rename" role="menuitem" tabindex="-1" aria-disabled="true">{{ $rlText('rename') }}</li>
            <li class="raccoon-layouts__menu-item raccoon-layouts__menu-item--copy raccoon-layouts__menu-item--needs-selection"
                data-rl="item-copy" role="menuitem" tabindex="-1" aria-disabled="true">{{ $rlText('copy') }}</li>
            <li class="raccoon-layouts__menu-item raccoon-layouts__menu-item--set-default raccoon-layouts__menu-item--needs-selection"
                data-rl="item-set-default" role="menuitem" tabindex="-1" aria-disabled="true">{{ $rlText('setDefault') }}</li>
            <li class="raccoon-layouts__menu-item raccoon-layouts__menu-item--toggle-public raccoon-layouts__menu-item--needs-selection"
                data-rl="item-toggle-public" role="menuitem" tabindex="-1" aria-disabled="true" hidden>{{ $rlText('makePublic') }}</li>
            <li class="raccoon-layouts__menu-divider" role="separator"></li>
            <li class="raccoon-layouts__menu-item raccoon-layouts__menu-item--delete raccoon-layouts__menu-item--danger raccoon-layouts__menu-item--needs-selection"
                data-rl="item-delete" role="menuitem" tabindex="-1" aria-disabled="true">{{ $rlText('delete') }}</li>
        </ul>
    </div>
</div>
@endif
