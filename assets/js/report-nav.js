(() => {
  const nav = document.querySelector('.side-nav');
  if (!nav) return;

  const updateNavOverflow = () => {
    const horizontal = window.matchMedia('(max-width: 700px)').matches;
    const hasOverflow = horizontal
      ? nav.scrollWidth > nav.clientWidth + 1
      : nav.scrollHeight > nav.clientHeight + 1;
    nav.classList.toggle('is-scrollable', hasOverflow);
  };
  const scheduleOverflowCheck = () => window.requestAnimationFrame(updateNavOverflow);
  window.addEventListener('resize', scheduleOverflowCheck, { passive: true });
  if ('ResizeObserver' in window) {
    const navResizeObserver = new ResizeObserver(scheduleOverflowCheck);
    navResizeObserver.observe(nav);
    if (nav.parentElement) navResizeObserver.observe(nav.parentElement);
  }

  const icons = {
    'dashboard.php': '<rect x="3.5" y="3.5" width="7" height="7" rx="1.5"/><rect x="13.5" y="3.5" width="7" height="7" rx="1.5"/><rect x="3.5" y="13.5" width="7" height="7" rx="1.5"/><rect x="13.5" y="13.5" width="7" height="7" rx="1.5"/>',
    'clients.php': '<circle cx="9" cy="8" r="3.2"/><path d="M3.5 19c.6-3.2 2.4-4.8 5.5-4.8 2.3 0 3.9 1 4.8 2.8M16 8h4M16 12h4M16 16h4"/>',
    'items.php': '<path d="m12 3 8 4.5v9L12 21l-8-4.5v-9L12 3Z"/><path d="m4.5 7.8 7.5 4.3 7.5-4.3M12 12v8.5"/>',
    'employees.php': '<circle cx="9" cy="8" r="3"/><path d="M3.5 19c.5-3.1 2.3-4.7 5.5-4.7 3.1 0 4.9 1.6 5.5 4.7M16 5.5a3 3 0 0 1 0 5.8M17 14.5c2 .5 3.2 2 3.5 4.5"/>',
    'task-orders.php': '<path d="M6 3.5h8l4 4V20H6zM14 3.5V8h4M9 12h6M9 15.5h6"/>',
    'requisitions.php': '<path d="M8 4h8l1 2h3v14H4V6h3l1-2Z"/><path d="M9 10h6M9 13.5h6M9 17h4"/>',
    'delivery-challans.php': '<path d="M4 4h16v12H4zM8 20h8M12 16v4M7 9h10M7 12h6"/>',
    'bills.php': '<path d="M6 3.5h12V21l-3-1.8L12 21l-3-1.8L6 21zM9 8h6M9 11.5h6M9 15h3"/>',
    'payment-history.php': '<path d="M4 6.5h16v13H4zM7 4.5h10M8 10h8M8 13.5h5"/><circle cx="17" cy="16.5" r="2.5"/>',
    'reports.php': '<path d="M4 19.5h16M6 16V9m6 7V4m6 12v-5"/>',
    'materials-details.php': '<path d="M4 6h16M4 12h16M4 18h16"/><circle cx="8" cy="6" r="1.5"/><circle cx="15" cy="12" r="1.5"/><circle cx="10" cy="18" r="1.5"/>',
    'users.php': '<circle cx="9" cy="8" r="3"/><path d="M3.5 19c.5-3.1 2.3-4.7 5.5-4.7 3.1 0 4.9 1.6 5.5 4.7M16 5.5a3 3 0 0 1 0 5.8M17 14.5c2 .5 3.2 2 3.5 4.5"/>',
    'app-control.php': '<circle cx="12" cy="12" r="3"/><path d="m19.4 15 .1.1 1.4 1.1-1.4 2.4-1.7-.7a8 8 0 0 1-1.5.9L16 20.5h-2.8l-.4-1.8a8 8 0 0 1-1.6-.6l-1.6.8-1.8-2 1.1-1.4a7 7 0 0 1-.2-1.7l-1.6-1 1-2.6 1.9.1a7 7 0 0 1 1.3-1.1l.2-1.9 2.7-.5.9 1.7a8 8 0 0 1 1.7.4l1.5-1.2 2.1 1.7-.7 1.8c.3.5.5 1 .5 1.6l1.8.6-.5 2.7-1.9.4Z"/>',
    'activities.php': '<path d="M4 12h3l2-6 4 12 2-6h5"/>'
  };

  const current = location.pathname.split('/').pop().toLowerCase();
  const activeMap = {
    'client-form.php': 'clients.php', 'item-form.php': 'items.php',
    'employee-form.php': 'employees.php', 'employee-view.php': 'employees.php',
    'task-order-form.php': 'task-orders.php', 'task-order-view.php': 'task-orders.php',
    'delivery-challan-form.php': 'delivery-challans.php', 'delivery-challan-view.php': 'delivery-challans.php',
    'delivery-challan-edit.php': 'delivery-challans.php', 'delivery-challan-comment.php': 'delivery-challans.php',
    'requisition-form.php': 'requisitions.php', 'requisition-view.php': 'requisitions.php',
    'material-detail-form.php': 'items.php', 'material-details-view.php': 'items.php', 'materials-details.php': 'items.php',
    'bill-form.php': 'bills.php', 'bill-edit.php': 'bills.php', 'bill-view.php': 'bills.php',
    'payment-history.php': 'bills.php', 'money-receipt.php': 'bills.php', 'deleted-money-receipts.php': 'bills.php',
    'users.php': 'app-control.php', 'app-control.php': 'app-control.php', 'activities.php': 'app-control.php'
  };
  const activeHref = activeMap[current] || current;

  function render(items) {
    const fragment = document.createDocumentFragment();
    items.forEach(item => {
      if (item.type === 'section') {
        const section = document.createElement('p');
        section.className = 'side-label';
        section.textContent = item.label;
        fragment.append(section);
        return;
      }
      const link = document.createElement('a');
      link.className = 'nav-link';
      link.href = item.href;
      if (item.href === activeHref) {
        link.classList.add('active');
        link.setAttribute('aria-current', 'page');
      }
      const icon = document.createElement('span');
      icon.className = 'nav-icon';
      icon.setAttribute('aria-hidden', 'true');
      const svg = document.createElementNS('http://www.w3.org/2000/svg', 'svg');
      svg.setAttribute('viewBox', '0 0 24 24');
      svg.innerHTML = icons[item.href] || '<circle cx="12" cy="12" r="8"/>';
      icon.append(svg);
      const label = document.createElement('span');
      label.textContent = item.label;
      link.append(icon, label);
      fragment.append(link);
    });
    nav.replaceChildren(fragment);
    scheduleOverflowCheck();
  }

  fetch('workspace-navigation.php', { credentials: 'same-origin', cache: 'no-store' })
    .then(response => response.ok ? response.json() : Promise.reject(new Error('Navigation unavailable')))
    .then(data => {
      if (!Array.isArray(data.items)) return;
      document.querySelectorAll('.sidebar > .side-label').forEach(label => label.remove());
      render(data.items);
    })
    .catch(() => {
      const oldLinks = [...nav.querySelectorAll('a.nav-link')];
      if (!oldLinks.some(a => a.getAttribute('href') === 'reports.php')) {
        const section = document.createElement('p');
        section.className = 'side-label';
        section.textContent = 'REPORTS';
        const link = document.createElement('a');
        link.className = 'nav-link';
        link.href = 'reports.php';
        link.textContent = 'Daily Report';
        if (activeHref === 'reports.php') link.classList.add('active');
        nav.append(section, link);
        scheduleOverflowCheck();
      }
    });
})();
