// SPDX-License-Identifier: AGPL-3.0-or-later

/** Seconds since 1970 to the value of a datetime-local field, in the browser's time zone. */
export function toLocalInput(seconds) {
	if (!seconds) return ''
	const date = new Date(seconds * 1000)
	const pad = (number) => String(number).padStart(2, '0')
	return `${date.getFullYear()}-${pad(date.getMonth() + 1)}-${pad(date.getDate())}T${pad(date.getHours())}:${pad(date.getMinutes())}`
}

/**
 * The reverse. The field knows no seconds, so an unchanged field must return
 * the original value and not one that is rounded down.
 */
export function fromLocalInput(value, original = 0) {
	if (value === toLocalInput(original)) return original
	return value === '' ? 0 : Math.floor(new Date(value).getTime() / 1000)
}

export const toList = (text) => text.split(',').map((item) => item.trim()).filter(Boolean)
