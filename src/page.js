// SPDX-License-Identifier: AGPL-3.0-or-later
import { t } from '@nextcloud/l10n'
import { deleteRule, listRules } from './api.js'
import { h } from './form.js'

const EVENTS = {
	upload: () => t('filebell', 'New files and folders'),
	change: () => t('filebell', 'Changes'),
	delete: () => t('filebell', 'Deletions'),
	download: () => t('filebell', 'Downloads'),
}

function describe(rule) {
	const parts = [rule.events.map((key) => EVENTS[key]()).join(', ')]
	const now = Date.now() / 1000
	if (rule.expiresAt > 0 && rule.expiresAt <= now) parts.push(t('filebell', 'ended'))
	else if (rule.snoozedUntil > now) parts.push(t('filebell', 'paused'))
	return parts.join(' · ')
}

class Overview extends HTMLElement {
	connectedCallback() {
		this.load()
		this.addEventListener('filebell-changed', ({ target, detail }) => {
			target.closest('li').querySelector('.filebell-hint').textContent = describe(detail)
		})
		this.addEventListener('filebell-removed', ({ target }) => this.drop(target.closest('li')))
	}

	async load() {
		this.replaceChildren(h('p', { role: 'status' }, t('filebell', 'Loading …')))
		try {
			const rules = await listRules()
			this.replaceChildren(h('ul', { className: 'filebell-list' }, ...rules.map((rule) => this.item(rule))))
			this.showEmpty()
		} catch (error) {
			this.replaceChildren(
				h('p', { className: 'filebell-error', role: 'alert' }, error.message),
				h('button', { type: 'button', onclick: () => this.load() }, t('filebell', 'Try again')))
		}
	}

	item(rule) {
		if (rule.file === null) {
			const item = h('li', {},
				h('strong', {}, t('filebell', 'Deleted or no longer shared with you')),
				h('span', { className: 'filebell-hint' }, describe(rule)))
			item.append(h('button', {
				type: 'button',
				onclick: async ({ target }) => {
					target.disabled = true
					try {
						await deleteRule(rule.fileId)
						this.drop(item)
					} catch (error) {
						target.disabled = false
						target.textContent = t('filebell', 'Try again')
					}
				},
			}, t('filebell', 'Unsubscribe')))
			return item
		}
		const name = rule.file.path.split('/').pop() || t('filebell', 'All files')
		const details = h('details', {},
			h('summary', {}, h('strong', {}, name), h('span', { className: 'filebell-path' }, rule.file.path),
				h('span', { className: 'filebell-hint' }, describe(rule))),
			h('a', { href: rule.file.url }, t('filebell', 'Show in Files')))
		details.addEventListener('toggle', () => {
			if (details.open && !details.querySelector('filebell-rule-form')) {
				details.append(h('filebell-rule-form', { fileId: rule.fileId }))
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
			this.replaceChildren(h('p', {}, t('filebell', 'You have no subscriptions yet.')))
		}
	}
}

customElements.define('filebell-overview', Overview)
