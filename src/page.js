// SPDX-License-Identifier: AGPL-3.0-or-later
import { t } from '@nextcloud/l10n'
import { deleteRule, listRules } from './api.js'
import { h } from './form.js'

const EVENTS = {
	upload: () => t('watchdog', 'New files and folders'),
	change: () => t('watchdog', 'Changes'),
	delete: () => t('watchdog', 'Deletions'),
	download: () => t('watchdog', 'Downloads'),
}

function describe(rule) {
	const parts = [rule.events.map((key) => EVENTS[key]()).join(', ')]
	const now = Date.now() / 1000
	if (rule.expiresAt > 0 && rule.expiresAt <= now) parts.push(t('watchdog', 'ended'))
	else if (rule.snoozedUntil > now) parts.push(t('watchdog', 'paused'))
	return parts.join(' · ')
}

class Overview extends HTMLElement {
	connectedCallback() {
		this.load()
		this.addEventListener('watchdog-changed', ({ target, detail }) => {
			target.closest('li').querySelector('.watchdog-hint').textContent = describe(detail)
		})
		this.addEventListener('watchdog-removed', ({ target }) => this.drop(target.closest('li')))
	}

	async load() {
		this.replaceChildren(h('p', { role: 'status' }, t('watchdog', 'Loading …')))
		try {
			const rules = await listRules()
			this.replaceChildren(h('ul', { className: 'watchdog-list' }, ...rules.map((rule) => this.item(rule))))
			this.showEmpty()
		} catch (error) {
			this.replaceChildren(
				h('p', { className: 'watchdog-error', role: 'alert' }, error.message),
				h('button', { type: 'button', onclick: () => this.load() }, t('watchdog', 'Try again')))
		}
	}

	item(rule) {
		if (rule.file === null) {
			const item = h('li', {},
				h('strong', {}, t('watchdog', 'Deleted or no longer shared with you')),
				h('span', { className: 'watchdog-hint' }, describe(rule)))
			item.append(h('button', {
				type: 'button',
				onclick: async ({ target }) => {
					target.disabled = true
					try {
						await deleteRule(rule.fileId)
						this.drop(item)
					} catch (error) {
						target.disabled = false
						target.textContent = t('watchdog', 'Try again')
					}
				},
			}, t('watchdog', 'Unsubscribe')))
			return item
		}
		const name = rule.file.path.split('/').pop() || t('watchdog', 'All files')
		const details = h('details', {},
			h('summary', {}, h('strong', {}, name), h('span', { className: 'watchdog-path' }, rule.file.path),
				h('span', { className: 'watchdog-hint' }, describe(rule))),
			h('a', { href: rule.file.url }, t('watchdog', 'Show in Files')))
		details.addEventListener('toggle', () => {
			if (details.open && !details.querySelector('watchdog-rule-form')) {
				details.append(h('watchdog-rule-form', { fileId: rule.fileId }))
			}
		})
		return h('li', {}, details)
	}

	drop(item) {
		item?.remove()
		this.showEmpty()
	}

	showEmpty() {
		if (this.querySelector('li') === null) {
			this.replaceChildren(h('p', {}, t('watchdog', 'You have no subscriptions yet.')))
		}
	}
}

customElements.define('watchdog-overview', Overview)
