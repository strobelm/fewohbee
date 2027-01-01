import { Controller } from '@hotwired/stimulus';
import { request, send, serializeForm } from '../js/http.js';
import { showListStart } from '../js/utils.js';

/* stimulusFetch: 'lazy' */

/**
 * Check-in overview: typing in the search field reloads the list (content target) and keeps the
 * address in step, so a reload or the back button shows the same search. Chips, month and pages
 * are plain links; the property select sends its form.
 *
 * The guest list menu loads when it opens; when its fields change, only the summary below them
 * does, so typing a date is not interrupted. Its download marks stays as exported, so summary and
 * list load anew afterwards.
 */
export default class extends Controller {
    static targets = ['searchForm', 'searchInput', 'content', 'guestList', 'guestListSummary', 'guestListError'];
    static values = { url: String };

    disconnect() {
        clearTimeout(this.debounceTimer);
        this.abort?.abort();
        clearTimeout(this.guestListTimer);
        this.guestListAbort?.abort();
    }

    search() {
        clearTimeout(this.debounceTimer);
        this.debounceTimer = window.setTimeout(() => this.load(), 400);
    }

    submit(event) {
        event.preventDefault();
        clearTimeout(this.debounceTimer);
        this.load();
    }

    submitClosest(event) {
        event.currentTarget.form?.requestSubmit();
    }

    load() {
        const term = this.searchInputTarget.value.trim();
        // An empty search returns to the chips; the server remembers which one was open.
        const params = new URLSearchParams(term === '' ? {} : { search: term });
        const url = params.size > 0 ? `${this.urlValue}?${params}` : this.urlValue;

        this.abort?.abort();
        this.abort = new AbortController();
        request({
            url,
            target: this.contentTarget,
            signal: this.abort.signal,
            onSuccess: (html) => {
                this.contentTarget.innerHTML = html;
                showListStart(this.contentTarget);
                window.history.replaceState(window.history.state, '', url);
            },
        });
    }

    guestListChanged() {
        clearTimeout(this.guestListTimer);
        this.guestListTimer = window.setTimeout(() => this.loadGuestList(), 400);
    }

    loadGuestList() {
        const form = this.guestListTarget.querySelector('form');
        // A year half typed is outside the range of the field
        if (form && !form.checkValidity()) {
            return;
        }
        const data = new URLSearchParams(form ? serializeForm(form) : '');
        data.delete('_token');
        // The address holds the property already
        data.delete('subsidiary');

        this.guestListAbort?.abort();
        this.guestListAbort = new AbortController();
        request({
            url: this.guestListTarget.dataset.url,
            data,
            target: this.guestListTarget,
            loader: !form,
            signal: this.guestListAbort.signal,
            onSuccess: (html) => {
                const loaded = new DOMParser().parseFromString(html, 'text/html');
                const summary = loaded.querySelector('[data-checkins-target="guestListSummary"]');
                if (!summary) {
                    // Signed out meanwhile: the page asks for the login
                    window.location.reload();
                } else if (form) {
                    const focused = this.guestListSummaryTarget.contains(document.activeElement) ? document.activeElement.id : '';
                    this.guestListSummaryTarget.innerHTML = summary.innerHTML;
                    if (focused) {
                        document.getElementById(focused)?.focus();
                    }
                } else {
                    this.guestListTarget.innerHTML = html;
                }
            },
        });
    }

    async exportGuestList(event) {
        event.preventDefault();
        const form = event.currentTarget;
        form.querySelector('[type="submit"]').disabled = true;
        this.guestListErrorTarget.hidden = true;
        try {
            const response = await send(form.action, { method: 'POST', data: serializeForm(form) });
            if (!response.ok) {
                throw new Error(await response.text());
            }
            if (!response.headers.get('Content-Type')?.startsWith('text/csv')) {
                // Signed out meanwhile: this is the login page, not the file
                window.location.reload();

                return;
            }
            const name = /filename="?([^";]+)"?/.exec(response.headers.get('Content-Disposition') ?? '')?.[1];
            this.saveFile(await response.blob(), name ?? 'guests.csv');
            request({ url: window.location.href, target: this.contentTarget, loader: false });
        } catch (error) {
            this.guestListErrorTarget.textContent = error.message;
            this.guestListErrorTarget.hidden = false;
        }
        // The button comes back with the summary, if anything is left to export
        this.loadGuestList();
    }

    saveFile(blob, name) {
        const link = document.createElement('a');
        link.href = URL.createObjectURL(blob);
        link.download = name;
        link.click();
        window.setTimeout(() => URL.revokeObjectURL(link.href), 60000);
    }
}
