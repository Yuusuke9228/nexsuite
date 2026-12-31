const AppMultiPicker = (function () {
    const instances = new Map();
    const t = (key, params = {}, fallback = '') => window.AppI18n?.t?.(key, params, fallback) || fallback || key;
    const interpolate = (template, params = {}) => String(template || '').replace(/\{([a-zA-Z0-9_]+)\}/g, (all, key) => {
        if (!Object.prototype.hasOwnProperty.call(params, key)) {
            return all;
        }
        const value = params[key];
        return value === null || value === undefined ? '' : String(value);
    });

    function getSelect(selectOrId) {
        if (!selectOrId) {
            return null;
        }
        if (typeof selectOrId === 'string') {
            return document.getElementById(selectOrId);
        }
        return selectOrId;
    }

    function getSelectedValues(select) {
        if (!select) {
            return [];
        }
        return Array.from(select.selectedOptions || [])
            .map((option) => String(option.value || ''))
            .filter(Boolean);
    }

    function setSelectedValues(select, values) {
        if (!select) {
            return;
        }
        const selected = new Set((Array.isArray(values) ? values : []).map((value) => String(value)));
        Array.from(select.options || []).forEach((option) => {
            option.selected = selected.has(String(option.value));
        });
    }

    function createShell(select, config) {
        const shell = document.createElement('div');
        shell.className = 'app-multi-picker';

        const controls = document.createElement('div');
        controls.className = 'app-multi-picker__controls';

        const search = document.createElement('input');
        search.type = 'search';
        search.className = 'form-control form-control-sm app-multi-picker__search';
        search.placeholder = config.searchPlaceholder || t('multiPicker.searchPlaceholder', {}, 'Filter candidates');

        const actions = document.createElement('div');
        actions.className = 'app-multi-picker__actions';

        const selectAll = document.createElement('button');
        selectAll.type = 'button';
        selectAll.className = 'btn btn-sm btn-outline-secondary';
        selectAll.textContent = config.selectAllLabel || t('multiPicker.selectAll', {}, 'Select all');

        const clear = document.createElement('button');
        clear.type = 'button';
        clear.className = 'btn btn-sm btn-outline-secondary';
        clear.textContent = config.clearLabel || t('multiPicker.clear', {}, 'Clear');

        const count = document.createElement('span');
        count.className = 'app-multi-picker__count';

        actions.appendChild(selectAll);
        actions.appendChild(clear);
        actions.appendChild(count);
        controls.appendChild(search);
        controls.appendChild(actions);

        const chips = document.createElement('div');
        chips.className = 'app-multi-picker__chips';

        const list = document.createElement('div');
        list.className = 'app-multi-picker__list';

        const empty = document.createElement('div');
        empty.className = 'app-multi-picker__empty';
        empty.textContent = config.emptyText || t('multiPicker.empty', {}, 'No candidates found.');

        shell.appendChild(controls);
        shell.appendChild(chips);
        shell.appendChild(list);
        shell.appendChild(empty);
        select.insertAdjacentElement('afterend', shell);
        select.classList.add('app-multi-picker__native');

        const state = {
            select,
            shell,
            search,
            selectAll,
            clear,
            count,
            chips,
            list,
            empty,
            config,
            query: ''
        };

        search.addEventListener('input', () => {
            state.query = (search.value || '').trim().toLowerCase();
            render(state);
        });

        selectAll.addEventListener('click', () => {
            if (select.disabled) {
                return;
            }
            const visibleValues = getVisibleOptions(state).map((option) => String(option.value));
            const selected = new Set(getSelectedValues(select));
            visibleValues.forEach((value) => selected.add(value));
            setSelectedValues(select, Array.from(selected));
            render(state);
        });

        clear.addEventListener('click', () => {
            if (select.disabled) {
                return;
            }
            setSelectedValues(select, []);
            render(state);
        });

        return state;
    }

    function getOptions(select) {
        return Array.from(select.options || []).filter((option) => !option.disabled && String(option.value || '') !== '');
    }

    function getVisibleOptions(state) {
        const options = getOptions(state.select);
        if (!state.query) {
            return options;
        }
        return options.filter((option) => String(option.textContent || option.label || '')
            .toLowerCase()
            .includes(state.query));
    }

    function render(state) {
        const { select, count, chips, list, empty, shell, search, selectAll, clear, config } = state;
        const selectedValues = new Set(getSelectedValues(select));
        const visibleOptions = getVisibleOptions(state);
        const allOptions = getOptions(select);

        shell.classList.toggle('is-disabled', !!select.disabled);
        search.disabled = !!select.disabled;
        selectAll.disabled = !!select.disabled;
        clear.disabled = !!select.disabled;
        if (!config.searchPlaceholder) {
            search.placeholder = t('multiPicker.searchPlaceholder', {}, 'Filter candidates');
        }
        if (!config.selectAllLabel) {
            selectAll.textContent = t('multiPicker.selectAll', {}, 'Select all');
        }
        if (!config.clearLabel) {
            clear.textContent = t('multiPicker.clear', {}, 'Clear');
        }
        if (!config.emptyText) {
            empty.textContent = t('multiPicker.empty', {}, 'No candidates found.');
        }

        count.textContent = interpolate(
            t('multiPicker.count', { count: selectedValues.size }, '{count} selected'),
            { count: selectedValues.size }
        );

        const selectedOptions = allOptions.filter((option) => selectedValues.has(String(option.value)));
        chips.innerHTML = '';
        if (selectedOptions.length) {
            selectedOptions.forEach((option) => {
                const chip = document.createElement('button');
                chip.type = 'button';
                chip.className = 'app-multi-picker__chip';
                chip.innerHTML = `<span>${escapeHtml(option.textContent || '')}</span><i class="fas fa-xmark"></i>`;
                chip.disabled = !!select.disabled;
                chip.addEventListener('click', () => {
                    const next = getSelectedValues(select).filter((value) => value !== String(option.value));
                    setSelectedValues(select, next);
                    render(state);
                });
                chips.appendChild(chip);
            });
        } else {
            const hint = document.createElement('div');
            hint.className = 'app-multi-picker__hint';
            hint.textContent = config.hintText || t('multiPicker.hint', {}, 'Select multiple options from the list below.');
            chips.appendChild(hint);
        }

        list.innerHTML = '';
        if (visibleOptions.length) {
            visibleOptions.forEach((option) => {
                const item = document.createElement('label');
                item.className = 'app-multi-picker__item';
                const checked = selectedValues.has(String(option.value));
                item.innerHTML = `
                    <input type="checkbox" class="form-check-input" ${checked ? 'checked' : ''} ${select.disabled ? 'disabled' : ''}>
                    <span>${escapeHtml(option.textContent || '')}</span>
                `;
                const checkbox = item.querySelector('input');
                checkbox?.addEventListener('change', () => {
                    const next = new Set(getSelectedValues(select));
                    if (checkbox.checked) {
                        next.add(String(option.value));
                    } else {
                        next.delete(String(option.value));
                    }
                    setSelectedValues(select, Array.from(next));
                    render(state);
                });
                list.appendChild(item);
            });
        }

        empty.hidden = visibleOptions.length > 0;
    }

    function escapeHtml(value) {
        return String(value || '')
            .replace(/&/g, '&amp;')
            .replace(/</g, '&lt;')
            .replace(/>/g, '&gt;')
            .replace(/"/g, '&quot;')
            .replace(/'/g, '&#039;');
    }

    function enhance(selectOrId, config = {}) {
        const select = getSelect(selectOrId);
        if (!select) {
            return null;
        }

        let state = instances.get(select);
        if (!state) {
            state = createShell(select, config);
            instances.set(select, state);
        } else {
            state.config = { ...state.config, ...config };
            if (config.searchPlaceholder) {
                state.search.placeholder = config.searchPlaceholder;
            }
            if (config.emptyText) {
                state.empty.textContent = config.emptyText;
            }
        }

        render(state);
        return state;
    }

    function refresh(selectOrId, config = {}) {
        return enhance(selectOrId, config);
    }

    window.addEventListener('app-language-changed', () => {
        instances.forEach((state) => {
            render(state);
        });
    });

    return {
        enhance,
        refresh,
        getSelectedValues,
        setSelectedValues
    };
})();

window.AppMultiPicker = AppMultiPicker;
