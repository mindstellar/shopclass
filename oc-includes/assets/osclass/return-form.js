/*
 * This file is part of Shopclass (Mindstellar).
 * Copyright (c) 2026 Navjot Tomer (Mindstellar) and contributors
 *
 * Distributed under the GNU General Public License v3.0 or later. See LICENSE.
 *
 * SPDX-License-Identifier: GPL-3.0-or-later
 */

/* The "Ask to return" form: a line's count is on while its box is ticked, and the note counts its characters. */
document.querySelectorAll('.osc-return').forEach((form) => {
    form.querySelectorAll('.ret-line').forEach((line) => {
        const box = line.querySelector('input[type=checkbox]');
        const count = line.querySelector('select');
        if (!box || !count) {
            return;
        }
        const sync = () => { count.disabled = !box.checked; };
        box.addEventListener('change', sync);
        sync();
    });
    const note = form.querySelector('textarea');
    const shown = form.querySelector('[data-osc-return-count]');
    if (note && shown) {
        const tell = () => { shown.textContent = `${note.value.length} / ${note.maxLength}`; };
        shown.hidden = false;
        note.addEventListener('input', tell);
        tell();
    }
});
