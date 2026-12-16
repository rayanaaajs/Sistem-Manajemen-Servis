'use strict';

(() => {
    const form = document.getElementById('cms-edit-form');

    if (form) {
        const category = document.getElementById('cms-category');
        const title = document.getElementById('cms-title');
        const description = document.getElementById('cms-description');
        const iconField = document.getElementById('cms-icon-field');
        const previewIcon = document.getElementById('cms-preview-icon');

        const render = () => {
            const numbered = category.value === 'cara_kerja';

            iconField.hidden = numbered;

            document.getElementById('cms-preview-title').textContent =
                title.value.trim() || 'Judul Card';

            document.getElementById('cms-preview-desc').textContent =
                description.value.trim() || 'Deskripsi card';

            const svg = form
                .querySelector('input[name="icon"]:checked')
                ?.parentElement.querySelector('svg');

            previewIcon.replaceChildren();

            if (numbered || !svg) {
                previewIcon.textContent = numbered ? '1' : '?';
            } else {
                previewIcon.append(svg.cloneNode(true));
            }
        };

        form.addEventListener('input', render);
        form.addEventListener('change', render);

        render();
    }

    // Modal tambah, edit, dan konfirmasi hapus.
    const panel =
        document.getElementById('cms-editor') ||
        document.getElementById('cms-delete');

    if (
        panel &&
        typeof HTMLDialogElement !== 'undefined' &&
        typeof HTMLDialogElement.prototype.showModal === 'function'
    ) {
        const dialog = document.createElement('dialog');

        dialog.className = 'cms-dialog';

        dialog.setAttribute(
            'aria-labelledby',
            panel.getAttribute('aria-labelledby')
        );

        panel.before(dialog);
        dialog.append(panel);

        dialog.addEventListener('cancel', (event) => {
            event.preventDefault();

            window.location.assign(panel.dataset.cancelUrl);
        });

        try {
            dialog.showModal();
        } catch {
            dialog.before(panel);
            dialog.remove();
        }
    }

    // Integrasi pencarian dengan search bar header Admin.
    const search = document.getElementById('searchNotaInput');

    const cards = [
        ...document.querySelectorAll('#cms-cards .cms-card')
    ];

    const empty = document.getElementById('cms-no-results');

    if (search && empty) {
        search.addEventListener('input', () => {
            const keyword = search.value
                .trim()
                .toLocaleLowerCase('id-ID');

            let matches = 0;

            for (const card of cards) {
                const title = card.querySelector('h3').textContent;
                const description = card.querySelector('p').textContent;

                const text = `${title} ${description}`
                    .toLocaleLowerCase('id-ID');

                card.hidden = !text.includes(keyword);

                if (!card.hidden) {
                    matches++;
                }
            }

            empty.hidden = !keyword || matches > 0;
        });
    }
})();