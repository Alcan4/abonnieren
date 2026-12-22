import assert from 'node:assert/strict'
import { test } from 'node:test'
import { fromLocalInput, toList, toLocalInput } from '../../../src/convert.js'

test('dates survive a round trip', () => {
	const time = Math.floor(new Date(2027, 6, 4, 9, 5).getTime() / 1000)
	assert.equal(toLocalInput(time), '2027-07-04T09:05')
	assert.equal(fromLocalInput('2027-07-04T09:05'), time)
	assert.equal(fromLocalInput('2027-07-04T09:05', time + 42), time + 42, 'an untouched field keeps its seconds')
	assert.equal(toLocalInput(0), '')
	assert.equal(fromLocalInput('', time), 0)
})

test('lists', () => assert.deepEqual(toList(' a, ,b c,'), ['a', 'b c']))
