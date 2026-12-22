// SPDX-License-Identifier: AGPL-3.0-or-later
import { t } from '@nextcloud/l10n'
import { deleteRule, getRule, saveRule } from './api.js'
import { fromLocalInput, toList, toLocalInput } from './convert.js'

/** Small helper: h('p', { className: 'x' }, 'text', child) */
export function h(tag, props = {}, ...children) {
	const element = Object.assign(document.createElement(tag), props)
	element.append(...children.filter((child) => child !== null))
	return element
}

const hint = (text) => h('p', { className: 'watchdog-hint' }, text)
const field = (label, input) => h('label', { className: 'watchdog-field' }, label, input)
const group = (title, ...children) => h('fieldset', {}, h('legend', {}, title), ...children)
const text = (value, placeholder = '', maxLength = 1000) => h('input', { type: 'text', value, placeholder, maxLength })

function check(label, checked, disabled = false) {
	const input = h('input', { type: 'checkbox', checked, disabled })
	return { input, row: h('label', { className: 'watchdog-check' }, input, label) }
}

function choice(options, value) {
	const select = h('select')
	for (const [key, label] of options) select.append(h('option', { value: String(key) }, label))
	if (![...select.options].some((option) => option.value === String(value))) {
		// A value set through the API must survive saving the form.
		select.append(h('option', { value: String(value) }, t('watchdog', '{seconds} seconds', { seconds: value })))
	}
	select.value = String(value)
	return select
}

/** The settings of one subscription, used in the Files sidebar and on the overview page. */
export class RuleForm extends HTMLElement {
	#fileId = ''
	#request = 0

	get fileId() { return this.#fileId }
	set fileId(value) {
		if (value === this.#fileId) return // The Files app sets the same file again on every refresh.
		this.#fileId = value
		if (this.isConnected) this.load()
	}

	connectedCallback() {
		if (this.childElementCount === 0) this.load()
	}

	async load() {
		const request = ++this.#request
		if (!this.#fileId) return
		this.replaceChildren(h('p', { className: 'watchdog-hint', role: 'status' }, t('watchdog', 'Loading …')))
		try {
			const rule = await getRule(this.#fileId)
			if (request === this.#request) this.render(rule)
		} catch (error) {
			if (request !== this.#request) return
			this.replaceChildren(
				h('p', { className: 'watchdog-error', role: 'alert' }, error.message),
				h('button', { type: 'button', onclick: () => this.load() }, t('watchdog', 'Try again')),
			)
		}
	}

	render(rule, message = '') {
		const folder = rule.file.folder
		const isNew = !rule.exists

		const events = {}
		for (const [key, label] of [
			['upload', t('watchdog', 'New files and folders')],
			['change', t('watchdog', 'Changes')],
			['delete', t('watchdog', 'Deletions')],
			['download', t('watchdog', 'Downloads')],
		]) {
			if (key !== 'upload' || folder) events[key] = check(label, rule.events.includes(key))
		}
		const recursive = check(t('watchdog', 'Include subfolders'), rule.recursive)
		const email = check(t('watchdog', 'Email'), rule.email && rule.hasEmail, !rule.hasEmail)
		const notification = check(t('watchdog', 'Notification in Nextcloud'), rule.notification || (isNew && !rule.hasEmail))

		const digest = choice([
			['off', t('watchdog', 'Soon after the event')],
			['hourly', t('watchdog', 'Every hour')],
			['daily', t('watchdog', 'Once a day')],
		], rule.digest)
		const digestAt = h('input', { type: 'time', value: rule.digestAt, required: true })
		const digestAtRow = field(t('watchdog', 'Time of the daily email'), digestAt)
		const quiet = check(t('watchdog', 'No emails during quiet hours'), rule.quietFrom !== '')
		const quietFrom = h('input', { type: 'time', value: rule.quietFrom || '22:00', required: true })
		const quietTo = h('input', { type: 'time', value: rule.quietTo || '07:00', required: true })
		const quietRow = h('div', { className: 'watchdog-pair' },
			field(t('watchdog', 'From'), quietFrom), field(t('watchdog', 'Until'), quietTo))
		const timezone = text(rule.timezone, t('watchdog', 'Time zone of your account'), 64)
		const zones = h('datalist', { id: `watchdog-zones-${this.#fileId}` },
			...(Intl.supportedValuesOf?.('timeZone') ?? []).map((value) => h('option', { value })))
		timezone.setAttribute('list', zones.id)
		const timezoneRow = field(t('watchdog', 'Time zone'), timezone)
		const emailOptions = group(t('watchdog', 'When to send emails'),
			digest, digestAtRow, quiet.row, quietRow, timezoneRow, zones)
		digest.ariaLabel = t('watchdog', 'When to send emails')

		const repeatAfter = choice([
			[0, t('watchdog', 'Report every time')],
			[60, t('watchdog', '1 minute')],
			[600, t('watchdog', '10 minutes')],
			[3600, t('watchdog', '1 hour')],
			[86400, t('watchdog', '1 day')],
		], rule.repeatAfter)
		const skipExtensions = text(rule.skipExtensions.join(', '), 'tmp, bak')
		const skipFolders = text(rule.skipFolders.join(', '), t('watchdog', 'Archive, Projects/Drafts'), 5000)
		const snoozedUntil = h('input', { type: 'datetime-local', value: toLocalInput(rule.snoozedUntil) })
		const expiresAt = h('input', { type: 'datetime-local', value: toLocalInput(rule.expiresAt) })
		const expired = rule.expiresAt > 0 && rule.expiresAt * 1000 <= Date.now()

		const more = h('details', {
			className: 'watchdog-more',
			open: rule.digest !== 'off' || rule.quietFrom !== '' || rule.skipExtensions.length > 0
				|| rule.skipFolders.length > 0 || rule.snoozedUntil > 0 || rule.expiresAt > 0,
		},
		h('summary', {}, t('watchdog', 'More settings')),
		emailOptions,
		group(t('watchdog', 'Leave out'),
			field(t('watchdog', 'Same event for the same file within'), repeatAfter),
			field(t('watchdog', 'File types'), skipExtensions),
			folder ? field(t('watchdog', 'Subfolders'), skipFolders) : null),
		group(t('watchdog', 'Pause or end'),
			field(t('watchdog', 'Pause until'), snoozedUntil),
			field(t('watchdog', 'End on'), expiresAt)))

		const status = h('p', { className: 'watchdog-success', role: 'status' }, message)
		const save = h('button', { type: 'submit', className: 'primary' }, isNew ? t('watchdog', 'Subscribe') : t('watchdog', 'Save'))
		const remove = isNew ? null : h('button', { type: 'button' }, t('watchdog', 'Unsubscribe'))

		const update = () => {
			emailOptions.hidden = !email.input.checked
			digestAtRow.hidden = digestAt.disabled = digest.value !== 'daily'
			quietRow.hidden = quietFrom.disabled = quietTo.disabled = !quiet.input.checked
			timezoneRow.hidden = digest.value !== 'daily' && !quiet.input.checked
		}
		const collect = () => ({
			events: Object.keys(events).filter((key) => events[key].input.checked),
			...(folder ? { recursive: recursive.input.checked, skipFolders: toList(skipFolders.value) } : {}),
			email: email.input.checked,
			notification: notification.input.checked,
			digest: digest.value,
			digestAt: digestAt.value || rule.digestAt,
			quietFrom: quiet.input.checked ? quietFrom.value : '',
			quietTo: quiet.input.checked ? quietTo.value : '',
			timezone: timezone.value.trim(),
			repeatAfter: Number(repeatAfter.value),
			skipExtensions: toList(skipExtensions.value),
			snoozedUntil: fromLocalInput(snoozedUntil.value, rule.snoozedUntil),
			expiresAt: fromLocalInput(expiresAt.value, rule.expiresAt),
		})
		const run = async (action) => {
			const request = this.#request
			save.disabled = true
			if (remove) remove.disabled = true
			status.textContent = ''
			try {
				await action(() => request === this.#request)
			} catch (error) {
				status.className = 'watchdog-error'
				status.textContent = error.message
			} finally {
				save.disabled = false
				if (remove) remove.disabled = false
			}
		}

		const form = h('form', {
			className: 'watchdog-form',
			onchange: update,
			onsubmit: (event) => {
				event.preventDefault()
				run(async (isCurrent) => {
					const saved = await saveRule(rule.fileId, collect())
					if (isCurrent()) this.render(saved, t('watchdog', 'Saved'))
					this.dispatchEvent(new CustomEvent('watchdog-changed', { bubbles: true, detail: saved }))
				})
			},
		},
		expired ? h('p', { className: 'watchdog-error' }, t('watchdog', 'This subscription has ended. Choose a later date to use it again.')) : null,
		group(t('watchdog', 'Tell me about'), ...Object.values(events).map((event) => event.row), folder ? recursive.row : null),
		group(t('watchdog', 'By'), email.row, notification.row,
			rule.hasEmail ? null : hint(t('watchdog', 'Your account has no email address. Add one in your personal settings.'))),
		more,
		status,
		h('div', { className: 'watchdog-actions' }, save, remove))

		if (remove) {
			remove.onclick = () => run(async (isCurrent) => {
				await deleteRule(rule.fileId)
				if (isCurrent()) await this.load()
				this.dispatchEvent(new CustomEvent('watchdog-removed', { bubbles: true, detail: { fileId: rule.fileId } }))
			})
		}
		update()
		this.replaceChildren(form)
	}
}

if (!customElements.get('watchdog-rule-form')) customElements.define('watchdog-rule-form', RuleForm)
