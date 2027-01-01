// The check-in overview with a mouse: typing a search reloads the list without leaving the page,
// a row opens its reservation at the check-in, and its check-in menu acts in the row, where the
// invitation goes out and the menu comes back open with the outcome. On a narrow phone the menu
// stays on the screen. The guest list keeps its fields while a date is typed, downloads the file and
// marks the stay. Every test makes a reservation of its own and deletes it again; the online
// check-in is switched on for this file and off again afterwards, as in the prepared database.
import assert from 'node:assert/strict';
import { after, before } from 'node:test';
import { baseUrl, closeDialog, controllersLoaded, signedInPage, uiTest, waitForDialog } from './support/app.mjs';
import { runSql } from './support/database.mjs';
import { openPlan } from './support/plan.mjs';
import { withReservation } from './support/reservation.mjs';

let browserPage;
let phonePage;
before(async () => {
    // An invitation needs the check-in on, a template for it and an address its link can use.
    runSql(`UPDATE guest_check_in_config SET enabled = 1, invitation_template_id = (
        SELECT t.id FROM templates t JOIN template_types tt ON tt.id = t.template_type_id
        WHERE tt.name = 'TEMPLATE_RESERVATION_EMAIL' ORDER BY t.id LIMIT 1)`);
    runSql(`UPDATE app_settings SET public_base_url = 'https://fewohbee.example.com'`);
    browserPage = await signedInPage({ width: 1440, height: 900 });
    phonePage = await signedInPage({ width: 360, height: 740, touch: true });
});
after(async () => {
    try {
        await browserPage?.close();
        await phonePage?.close();
    } finally {
        runSql('UPDATE guest_check_in_config SET enabled = 0, invitation_template_id = NULL');
        runSql('UPDATE app_settings SET public_base_url = NULL');
    }
});
const page = () => browserPage;

/** Today as the plan names its days */
const today = () => {
    const now = new Date();

    return `${now.getFullYear()}-${String(now.getMonth() + 1).padStart(2, '0')}-${String(now.getDate()).padStart(2, '0')}`;
};

const search = '[data-checkins-target="searchInput"]';
const month = '#checkins-month';
const rows = '[data-checkins-target="content"] tbody tr';
const rowOf = (id) => `[data-checkins-target="content"] tr:has([data-row-link-target="link"][data-url*="/reservation/get/${id}?"])`;

/** The overview with only this reservation, found by its number */
async function openRow(page, reservation) {
    await page.goto(`${baseUrl}/operations/checkins?search=${reservation.id}`);
    await page.waitFor(rowOf(reservation.id));
    await controllersLoaded(page, 'checkins', 'frontdesk-checkin', 'row-link');
}

uiTest('typing a search reloads the list in the page and keeps it in the address', page, async (page) => {
    await withReservation(page, {}, async (reservation) => {
        await page.goto(`${baseUrl}/operations/checkins?view=all`);
        await page.waitFor(month);
        await controllersLoaded(page, 'checkins');
        await page.evaluate(() => { window.browserTestSamePage = true; });

        await page.fill(search, String(reservation.id));
        await page.waitFor(`() => document.querySelectorAll(${JSON.stringify(rows)}).length === 1
            && document.querySelector(${JSON.stringify(rowOf(reservation.id))}) !== null`,
        { message: 'the list does not show the reservation searched for alone' });
        assert.equal(await page.evaluate(() => window.browserTestSamePage), true, 'the search loaded the whole page again');
        assert.equal(await page.evaluate(() => new URL(window.location.href).searchParams.get('search')), String(reservation.id));
        assert.equal(await page.count(month), 0, 'a search still shows the month');

        // Emptied, the month is back and the address forgets the search
        await page.fill(search, '');
        await page.waitFor(month, { message: 'the month does not come back' });
        assert.equal(await page.evaluate(() => new URL(window.location.href).searchParams.has('search')), false);
        await openPlan(page);
    });
});

uiTest('a row opens its reservation at the check-in, its check-in menu acts in the row', page, async (page) => {
    // Only a stay that has not ended can still be checked in, so only then is it worth inviting.
    await withReservation(page, { earliest: today() }, async (reservation) => {
        await openRow(page, reservation);
        const row = rowOf(reservation.id);

        // The menu opens in the row, not the reservation
        await page.click(`${row} [data-controller="frontdesk-checkin"] [data-bs-toggle="dropdown"]`);
        await page.waitFor(`${row} .dropdown-menu.show`);
        assert.equal(await page.count('#modalCenter.show'), 0, 'the menu opened the reservation');

        // The invitation goes out; the cell comes again with its menu open and the outcome on top
        await page.click(`${row} [data-frontdesk-checkin-intent-param="invite"]`);
        await page.waitFor(`${row} [data-frontdesk-checkin-notice-value="true"] .dropdown-menu.show [role="status"].text-success`,
            { message: 'the menu does not say the invitation went out' });
        assert.equal(await page.count('#modalCenter.show'), 0, 'inviting opened the reservation');

        // Loaded again, the row says when
        await openRow(page, reservation);
        assert.equal(await page.count(`${row} [data-invited-at]`), 1, 'the row does not say the guest was invited');

        // The row itself opens the reservation at its check-in
        await page.click(`${row} [data-row-link-target="link"]`);
        await waitForDialog(page);
        await page.waitFor('#modal-content-ajax #guest-checkin.tab-pane.active', { message: 'the reservation opens elsewhere than at its check-in' });
        await closeDialog(page);
        await openPlan(page);
    });
});

uiTest('on a narrow phone the check-in menu wraps its text and stays on the screen', page, async (page) => {
    await withReservation(page, { earliest: today() }, async (reservation) => {
        // The longest state text: a check-in the guest sent, waiting for review
        runSql(`INSERT INTO guest_check_in (selector, status, payload, first_submitted_at, last_submitted_at, created_at, reservation_id)
            VALUES (CONCAT('browsertest', LPAD(${Number(reservation.id)}, 11, '0')), 'submitted',
                '{"v": 1, "mainGuest": {"firstname": "Max", "lastname": "Mustermann"}, "companions": []}', NOW(), NOW(), NOW(), ${Number(reservation.id)})
            ON DUPLICATE KEY UPDATE status = 'submitted', payload = VALUES(payload), first_submitted_at = NOW(), last_submitted_at = NOW()`);
        const phone = phonePage;
        phone.errors.length = 0;
        await openRow(phone, reservation);
        const row = rowOf(reservation.id);

        await phone.tap(`${row} [data-controller="frontdesk-checkin"] [data-bs-toggle="dropdown"]`);
        await phone.waitFor(`${row} .dropdown-menu.show`);
        const menu = await phone.evaluate((selector) => {
            const box = document.querySelector(selector).getBoundingClientRect();
            return { left: box.left, right: box.right, screen: document.documentElement.clientWidth };
        }, `${row} .dropdown-menu.show`);
        assert.ok(menu.left >= 0 && menu.right <= menu.screen, `the menu runs off the screen: ${JSON.stringify(menu)}`);
        assert.deepEqual(phone.errors, [], 'The phone page logged JavaScript errors.');
        await openPlan(page);
    });
});

uiTest('the guest list keeps its fields while a date is typed, downloads once and marks the stay', page, async (page) => {
    await withReservation(page, { earliest: today() }, async (reservation) => {
        runSql(`INSERT INTO guest_check_in (selector, status, applied_at, created_at, reservation_id)
            VALUES (CONCAT('browserlist', LPAD(${Number(reservation.id)}, 11, '0')), 'applied', NOW(), NOW(), ${Number(reservation.id)})
            ON DUPLICATE KEY UPDATE status = 'applied', applied_at = NOW(), exported_at = NULL`);
        await openRow(page, reservation);
        // Catches the file instead of saving it
        await page.evaluate(() => {
            window.browserTestFiles = [];
            HTMLAnchorElement.prototype.click = function () {
                window.browserTestFiles.push({ name: this.download, text: fetch(this.href).then((response) => response.text()) });
            };
        });
        const menu = '[data-checkins-target="guestList"]';
        const ready = () => page.evaluate((selector) => document.querySelector(`${selector} [type="submit"]`)?.disabled === false, menu);

        await page.click('.dropdown:has([data-checkins-target="guestList"]) [data-bs-toggle="dropdown"]');
        await page.waitFor(`${menu} #guest-list-to`);

        // A year half typed asks for nothing; the full date loads the summary, not the field
        const setDate = (value) => page.evaluate((date) => {
            const field = document.querySelector('#guest-list-to');
            field.dataset.browserTestSame = '';
            field.focus();
            field.value = date;
            field.dispatchEvent(new Event('change', { bubbles: true }));
        }, value);
        await page.evaluate((selector) => { document.querySelector(`${selector} [data-test="guest-list-ready"]`).dataset.browserTestOld = ''; }, menu);
        await setDate('0002-01-01');
        await new Promise((resolve) => setTimeout(resolve, 800));
        assert.equal(await page.count(`${menu} [data-browser-test-old]`), 1, 'half a year loaded the summary');
        const last = new Date();
        last.setFullYear(last.getFullYear() + 2);
        await setDate(last.toISOString().slice(0, 10));
        await page.waitFor(`() => document.querySelector(${JSON.stringify(menu)} + ' [data-test="guest-list-ready"]:not([data-browser-test-old])') !== null`,
            { message: 'the new date does not load the summary' });
        assert.equal(await page.evaluate(() => document.activeElement?.matches('#guest-list-to[data-browser-test-same]')), true, 'the field was replaced while typing');
        assert.equal(await ready(), true, 'the stay is not ready');

        await page.click(`${menu} [type="submit"]`);
        await page.waitFor(`${rowOf(reservation.id)} [data-exported-at]`, { message: 'the row does not say the stay was exported' });
        const [file] = await page.evaluate(() => Promise.all(window.browserTestFiles.map(async ({ name, text }) => ({ name, text: await text }))));
        assert.match(file.name, /^guests_.+\.csv$/);
        assert.match(file.text, new RegExp(`^${Number(reservation.id)};`, 'm'));

        // Nothing is left, until exported stays are asked for again
        await page.waitFor(`${menu} [type="submit"][disabled]`, { message: 'the stay can be exported twice' });
        await page.click(`${menu} #guest-list-again`);
        await page.waitFor(`${menu} [type="submit"]:not([disabled])`, { message: 'an exported stay cannot be exported again' });
        await openPlan(page);
    });
});
