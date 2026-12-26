(() => {
    const form = document.querySelector('#companyProfileForm');
    const fileInput = document.querySelector('#companyLogo');
    const preview = document.querySelector('#logoPreview');
    const feedback = document.querySelector('#settingsFeedback');
    const removeLogo = form.querySelector('[name="remove_logo"]');

    function renderCurrentProfile(profile) {
        window.companyProfile = profile;
        const logoPath = profile.logo_path || '';
        const sidebarMark = document.querySelector('.brand-mark');
        const companyLabel = document.querySelector('.brand-name');
        const companyName = profile.company_name || 'Media Trade';
        if (sidebarMark) {
            sidebarMark.classList.toggle('brand-mark-image', Boolean(logoPath));
            sidebarMark.replaceChildren();
            if (logoPath) { const image = document.createElement('img'); image.src = logoPath; image.alt = ''; sidebarMark.append(image); }
            else sidebarMark.textContent = 'MT';
        }
        if (companyLabel) companyLabel.textContent = companyName;
        document.title = `App Control | ${companyName}`;
        const breadcrumb = document.querySelector('.topbar-label');
        if (breadcrumb?.firstChild) breadcrumb.firstChild.textContent = `${companyName} `;
        const footer = document.querySelector('footer');
        if (footer) footer.textContent = `${companyName} | App Control`;
    }

    fileInput.addEventListener('change', () => {
        const file = fileInput.files?.[0];
        if (!file) return;
        const image = document.createElement('img');
        image.alt = 'Company logo preview';
        image.src = URL.createObjectURL(file);
        preview.replaceChildren(image);
        if (removeLogo) removeLogo.checked = false;
    });
    removeLogo?.addEventListener('change', () => {
        if (removeLogo.checked) { fileInput.value = ''; preview.textContent = 'MT'; }
        else if (window.companyProfile?.logo_path) {
            const image = document.createElement('img'); image.alt = 'Company logo'; image.src = window.companyProfile.logo_path; preview.replaceChildren(image);
        }
    });

    form.addEventListener('submit', async event => {
        event.preventDefault(); feedback.textContent = 'Saving…';
        const button = form.querySelector('button[type="submit"]'); button.disabled = true;
        try {
            const response = await fetch('index.php?action=save_company_profile', { method: 'POST', body: new FormData(form) });
            const data = await response.json();
            if (!response.ok || !data.success) throw new Error(data.message || 'Could not save company profile.');
            renderCurrentProfile(data.profile);
            feedback.textContent = 'Company profile saved. Reload other open pages to see the updates.';
            const path = data.profile.logo_path;
            if (path) { const image = document.createElement('img'); image.alt = 'Company logo'; image.src = path; preview.replaceChildren(image); }
            else preview.textContent = 'MT';
            if (removeLogo) removeLogo.checked = false;
            const logoLabel = form.querySelector('.settings-logo-controls small');
            if (logoLabel) logoLabel.textContent = 'PNG, JPG, or WebP. Maximum file size: 5 MB.';
        } catch (error) { feedback.textContent = error.message; }
        finally { button.disabled = false; }
    });
})();
