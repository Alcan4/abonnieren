// SPDX-License-Identifier: AGPL-3.0-or-later
import { t } from '@nextcloud/l10n'
import { generateOcsUrl } from '@nextcloud/router'

async function call(method, path = '', body = undefined) {
	const response = await fetch(generateOcsUrl('/apps/watchdog/api/v1/rules' + path), {
		method,
		headers: {
			Accept: 'application/json',
			'Content-Type': 'application/json',
			'OCS-APIRequest': 'true',
			requesttoken: document.head.dataset.requesttoken,
		},
		body: body && JSON.stringify(body),
	})
	const data = (await response.json().catch(() => null))?.ocs?.data
	if (!response.ok) {
		throw new Error(data?.message || t('watchdog', 'The server did not answer as expected. Please try again.'))
	}
	return data
}

export const listRules = () => call('GET')
export const getRule = (fileId) => call('GET', `/${fileId}`)
export const saveRule = (fileId, rule) => call('PUT', `/${fileId}`, rule)
export const deleteRule = (fileId) => call('DELETE', `/${fileId}`)
