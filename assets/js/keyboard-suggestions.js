(() => {
    const normalize = value => String(value || '').trim().normalize('NFKC').toLocaleLowerCase();

    window.bindKeyboardSuggestions = (input, list, settings = {}) => {
        let activeIndex = -1;
        const options = () => [...list.querySelectorAll('.suggestion-option:not(:disabled)')];
        const setActive = index => {
            const items = options();
            items.forEach((item, i) => {
                item.classList.toggle('is-active', i === index);
                item.setAttribute('aria-selected', i === index ? 'true' : 'false');
            });
            activeIndex = index;
            if (index >= 0) items[index]?.scrollIntoView({ block: 'nearest' });
        };

        input.addEventListener('input', () => setActive(-1));
        input.addEventListener('keydown', event => {
            const items = options();
            if (event.key === 'ArrowDown' || event.key === 'ArrowUp') {
                if (!items.length) return;
                event.preventDefault();
                list.hidden = false;
                const direction = event.key === 'ArrowDown' ? 1 : -1;
                const next = activeIndex < 0
                    ? (direction === 1 ? 0 : items.length - 1)
                    : (activeIndex + direction + items.length) % items.length;
                setActive(next);
                return;
            }
            if (event.key === 'Enter') {
                const typed = normalize(input.value);
                const exact = items.find(item => normalize(item.dataset.value || item.textContent) === typed);
                const selected = activeIndex >= 0 ? items[activeIndex] : exact;
                if (selected) { event.preventDefault(); selected.click(); }
                else if (!settings.allowEnterWithoutSelection) event.preventDefault();
            } else if (event.key === 'Escape' && !list.hidden) {
                event.preventDefault();
                list.hidden = true;
                setActive(-1);
            }
        });

        list.addEventListener('mousemove', event => {
            const option = event.target.closest('.suggestion-option');
            if (!option) return;
            const index = options().indexOf(option);
            if (index >= 0) setActive(index);
        });

        return { normalize, reset: () => setActive(-1) };
    };
})();
