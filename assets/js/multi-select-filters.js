(() => {
    const controls = new WeakMap();
    const allOption = option => option.value === '' || option.value === 'all';

    function enhance(select, label) {
        if (!select || controls.has(select)) return;
        const selected = new Set([...select.options].filter(option => option.selected && !allOption(option)).map(option => option.value));
        const wrapper = document.createElement('div');
        wrapper.className = 'multi-filter';
        wrapper.dataset.filterLabel = label;
        const labelGroup = select.closest('label');
        if (labelGroup) {
            const group = document.createElement('div');
            group.className = (labelGroup.className || 'to-status-filter') + ' multi-filter-group';
            while (labelGroup.firstChild) group.append(labelGroup.firstChild);
            labelGroup.replaceWith(group);
        }
        const trigger = document.createElement('button');
        trigger.type = 'button';
        trigger.className = 'multi-filter-trigger';
        trigger.setAttribute('aria-haspopup', 'dialog');
        trigger.setAttribute('aria-expanded', 'false');
        const panel = document.createElement('div');
        panel.className = 'multi-filter-panel';
        panel.hidden = true;
        const tools = document.createElement('div');
        tools.className = 'multi-filter-tools';
        const selectAll = document.createElement('button');
        selectAll.type = 'button'; selectAll.textContent = 'Select all';
        const clear = document.createElement('button');
        clear.type = 'button'; clear.textContent = 'Clear';
        tools.append(selectAll, clear);
        const optionsBox = document.createElement('div');
        optionsBox.className = 'multi-filter-options';
        panel.append(tools, optionsBox);
        wrapper.append(trigger, panel);
        select.hidden = true;
        select.insertAdjacentElement('afterend', wrapper);

        const render = () => {
            const options = [...select.options].filter(option => !allOption(option));
            for (const value of [...selected]) if (!options.some(option => option.value === value)) selected.delete(value);
            optionsBox.replaceChildren();
            options.forEach(option => {
                const labelEl = document.createElement('label');
                labelEl.className = 'multi-filter-option';
                const checkbox = document.createElement('input');
                checkbox.type = 'checkbox'; checkbox.value = option.value; checkbox.checked = selected.has(option.value);
                checkbox.addEventListener('change', () => {
                    checkbox.checked ? selected.add(option.value) : selected.delete(option.value);
                    sync();
                });
                const text = document.createElement('span'); text.textContent = option.textContent;
                labelEl.append(checkbox, text); optionsBox.append(labelEl);
            });
            const chosen = options.filter(option => selected.has(option.value)).map(option => option.textContent.trim());
            const summary = chosen.length === 0 || chosen.length === options.length
                ? 'All'
                : chosen.length <= 2 ? chosen.join(', ') : `${chosen.slice(0, 2).join(', ')} +${chosen.length - 2}`;
            trigger.textContent = `${label}: ${summary}`;
            trigger.title = chosen.length ? chosen.join(', ') : `All ${label.toLocaleLowerCase()}`;
        };
        const sync = () => {
            [...select.options].forEach(option => { option.selected = selected.has(option.value); });
            render();
            select.dispatchEvent(new Event('change', { bubbles: true }));
        };
        selectAll.addEventListener('click', () => {
            [...select.options].filter(option => !allOption(option)).forEach(option => selected.add(option.value));
            sync();
        });
        clear.addEventListener('click', () => { selected.clear(); sync(); });
        trigger.addEventListener('click', () => {
            const open = panel.hidden;
            panel.hidden = !open;
            trigger.setAttribute('aria-expanded', String(open));
        });
        document.addEventListener('click', event => {
            if (!wrapper.contains(event.target)) { panel.hidden = true; trigger.setAttribute('aria-expanded', 'false'); }
        });
        document.addEventListener('keydown', event => {
            if (event.key === 'Escape' && !panel.hidden) { panel.hidden = true; trigger.setAttribute('aria-expanded', 'false'); trigger.focus(); }
        });
        controls.set(select, { selected, render, sync });
        render();
    }

    window.MultiSelectFilters = {
        enhance,
        refresh(select) { controls.get(select)?.render(); },
        values(select) { return [...(controls.get(select)?.selected || [])]; },
        clear(select) { const control = controls.get(select); if (control) { control.selected.clear(); control.sync(); } },
        setValues(select, values) { const control = controls.get(select); if (control) { control.selected.clear(); values.map(String).forEach(value => control.selected.add(value)); control.sync(); } }
    };
})();
