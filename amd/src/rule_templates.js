// This file is part of Moodle - https://moodle.org/
//
// Moodle is free software: you can redistribute it and/or modify
// it under the terms of the GNU General Public License as published by
// the Free Software Foundation, either version 3 of the License, or
// (at your option) any later version.
//
// Moodle is distributed in the hope that it will be useful,
// but WITHOUT ANY WARRANTY; without even the implied warranty of
// MERCHANTABILITY or FITNESS FOR A PARTICULAR PURPOSE.  See the
// GNU General Public License for more details.
//
// You should have received a copy of the GNU General Public License
// along with Moodle.  If not, see <https://www.gnu.org/licenses/>.

/**
 * Update untouched example messages when the condition of a new rule changes.
 *
 * @module     local_sisnotification/rule_templates
 * @copyright  2026 Thiago Serrao
 * @license    https://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */

/**
 * Ignore whitespace that editors may add between the template's paragraphs.
 *
 * @param {string} html
 * @returns {string}
 */
const normaliseHtml = (html) => html.replace(/>\s+</g, '><').trim();

/**
 * Replace the body if it still matches the example in the editor.
 *
 * @param {HTMLTextAreaElement} textarea
 * @param {string} previous
 * @param {string} next
 */
const updateBody = (textarea, previous, next) => {
    const tiny = window.tinyMCE?.get(textarea.id);
    const atto = document.getElementById(`${textarea.id}editable`);
    const current = tiny?.initialized ? tiny.getContent() : (atto?.innerHTML ?? textarea.value);
    if (normaliseHtml(current) !== normaliseHtml(previous)) {
        return;
    }
    if (tiny?.initialized) {
        tiny.setContent(next);
        tiny.save();
    } else {
        textarea.value = next;
        if (atto) {
            atto.innerHTML = next;
        }
    }
};

/**
 * Set up examples on the new rule form.
 */
export const init = () => {
    const condition = document.querySelector('[data-sisnotification-templates]');
    if (!condition) {
        return;
    }
    const [defaultExample, examples] = JSON.parse(condition.dataset.sisnotificationTemplates);
    const {elements} = condition.form;
    const subject = elements.namedItem('subject');
    const body = elements.namedItem('body[text]');
    let previous = examples[condition.value] ?? defaultExample;
    condition.addEventListener('change', () => {
        const next = examples[condition.value] ?? defaultExample;
        if (next === previous) {
            return;
        }
        if (subject.value === previous.subject) {
            subject.value = next.subject;
        }
        updateBody(body, previous.body, next.body);
        previous = next;
    });
};
