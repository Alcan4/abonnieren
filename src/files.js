// SPDX-License-Identifier: AGPL-3.0-or-later
import { registerSidebarTab } from '@nextcloud/files'
import { t } from '@nextcloud/l10n'
import bell from '../img/app-dark.svg'
import './form.js'

/** The Files app sets node, folder, view and active on this element. */
class FilesSidebarTab extends HTMLElement {
	#node = null
	#active = false
	#form = document.createElement('watchdog-rule-form')

	get node() { return this.#node }
	set node(value) { this.#node = value; this.#update() }
	get active() { return this.#active }
	set active(value) { this.#active = Boolean(value); this.#update() }

	connectedCallback() { this.append(this.#form); this.#update() }

	#update() {
		// Do not ask the server for every file someone clicks while another tab is open.
		if (this.#active && this.#node?.id) this.#form.fileId = String(this.#node.id)
	}
}

registerSidebarTab({
	id: 'watchdog',
	displayName: t('watchdog', 'Subscribe'),
	iconSvgInline: bell.replace('fill="#000"', 'fill="currentColor"'),
	order: 50,
	tagName: 'watchdog-files-sidebar-tab',
	enabled: ({ node }) => Boolean(node?.id),
	async onInit() {
		if (!customElements.get('watchdog-files-sidebar-tab')) {
			customElements.define('watchdog-files-sidebar-tab', FilesSidebarTab)
		}
	},
})
