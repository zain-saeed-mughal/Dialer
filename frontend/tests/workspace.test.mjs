import assert from 'node:assert/strict'
import test from 'node:test'
import { randomUUID } from 'node:crypto'
import { allowsWorkspaceOrigin, csrfHeader, apiRequest, ApiError } from '../src/workspace-api.ts'
import { fixtureDates, summarizeCalls } from '../src/operations-fixture.ts'
import { dayBounds, inBounds, optionLabel, presetDays, windowUrl } from '../src/date-range.ts'
import { pageNumbers, pageRows, projectRows } from '../src/table-data.ts'

test('chart, answered rate, campaign and roster metrics reconcile to their selected fixture day', () => {
  const first = summarizeCalls(fixtureDates[0])
  for (const date of fixtureDates) {
    const stats = summarizeCalls(date)
    assert.ok(stats.rows.every((row) => row.date === date))
    assert.equal(
      stats.rows.length,
      stats.hours.reduce((sum, h) => sum + h.answered + h.unanswered, 0),
    )
    assert.equal(
      stats.answered,
      stats.hours.reduce((sum, h) => sum + h.answered, 0),
    )
    assert.equal(stats.rate, Math.round((stats.answered * 100) / stats.rows.length))
    assert.equal(stats.agents, new Set(stats.rows.map((r) => r.agent)).size)
  }
  assert.notEqual(first.rows.length, summarizeCalls(fixtureDates[1]).rows.length)
})
test('date presets count back whole calendar days', () => {
  assert.deepEqual(presetDays('today', '2026-12-05'), { from: '2026-12-05', to: '2026-12-05' })
  assert.deepEqual(presetDays('yesterday', '2026-01-01'), { from: '2025-12-31', to: '2025-12-31' })
  assert.deepEqual(presetDays('7d', '2026-12-05'), { from: '2026-11-29', to: '2026-12-05' })
  assert.deepEqual(presetDays('14d', '2026-12-05'), { from: '2026-11-22', to: '2026-12-05' })
  assert.deepEqual(presetDays('1m', '2026-12-05'), { from: '2026-11-01', to: '2026-11-30' })
  assert.deepEqual(presetDays('1m', '2026-03-31'), { from: '2026-02-01', to: '2026-02-28' })
  assert.deepEqual(presetDays('1m', '2028-03-15'), { from: '2028-02-01', to: '2028-02-29' })
  assert.deepEqual(presetDays('1m', '2027-01-01'), { from: '2026-12-01', to: '2026-12-31' })
  assert.equal(optionLabel('7d', '2026-12-05'), 'Last 7 days · Nov 29 – Dec 5')
  assert.equal(optionLabel('today', '2026-12-05'), 'Today · Dec 5')
})
test('disposition report weeks run Monday to Sunday across year boundaries', () => {
  assert.deepEqual(presetDays('this-week','2027-01-03'),{from:'2026-12-28',to:'2027-01-03'})
  assert.deepEqual(presetDays('last-week','2027-01-04'),{from:'2026-12-28',to:'2027-01-03'})
})
test('date windows include the whole local day and keep other query parameters', () => {
  const now = new Date(2026, 11, 5, 15, 0)
  const bounds = dayBounds({ preset: 'today', from: '', to: '' }, now)
  assert.equal(inBounds(new Date(2026, 11, 5, 0, 0).toISOString(), bounds), true)
  assert.equal(inBounds(new Date(2026, 11, 5, 23, 59).toISOString(), bounds), true)
  assert.equal(inBounds(new Date(2026, 11, 6, 0, 0).toISOString(), bounds), false)
  assert.equal(inBounds(new Date(2026, 11, 4, 23, 59).toISOString(), bounds), false)
  assert.equal(inBounds(null, bounds), false)
  assert.equal(inBounds(null, dayBounds({ preset: 'all', from: '', to: '' }, now)), true)
  assert.equal(windowUrl('/x?include_archived=1', { preset: 'all', from: '', to: '' }, now), '/x?include_archived=1')
  assert.match(windowUrl('/x?a=1', { preset: 'today', from: '', to: '' }, now), /^\/x\?a=1&from=[^&]+Z&to=[^&]+Z$/)
})
test('page buttons keep the ends and current page visible', () => {
  assert.deepEqual(pageNumbers(1, 1), [1])
  assert.deepEqual(pageNumbers(3, 7), [1, 2, 3, 4, 5, 6, 7])
  assert.deepEqual(pageNumbers(1, 20), [1, 2, 3, 4, 5, null, 20])
  assert.deepEqual(pageNumbers(10, 20), [1, null, 9, 10, 11, null, 20])
  assert.deepEqual(pageNumbers(20, 20), [1, null, 16, 17, 18, 19, 20])
})
test('browser table search, natural ordering and page-clamping retain valid pages', () => {
  const source = [{ value: 'Agent 10' }, { value: 'Queue' }, { value: 'Agent 2' }]
  const result = projectRows(
    source,
    'aGENT',
    (r) => [r.value],
    (r) => r.value,
    'asc',
  )
  assert.deepEqual(
    result.map((r) => r.value),
    ['Agent 2', 'Agent 10'],
  )
  assert.deepEqual(pageRows(result, 9, 1), { rows: [source[0]], page: 2, last: 2 })
  assert.equal(source[0].value, 'Agent 10')
})
test('CSRF token is read by exact cookie name and invalid encoding is refused', () => {
  assert.equal(csrfHeader('other=x; XSRF-TOKEN=some%2Bsafe%3D'), 'some+safe=')
  assert.equal(csrfHeader('prefix-XSRF-TOKEN=something'), null)
  assert.equal(csrfHeader('XSRF-TOKEN=%ZZ'), null)
})
test('the public demo only allows the configured HTTPS origin', () => {
  const demo = 'https://dialer.example.test'
  assert.equal(allowsWorkspaceOrigin(new URL('http://127.0.0.1:5173')), true)
  assert.equal(allowsWorkspaceOrigin(new URL(demo)), false)
  assert.equal(allowsWorkspaceOrigin(new URL(demo), demo), true)
  assert.equal(allowsWorkspaceOrigin(new URL('http://dialer.example.test'), demo), false)
  assert.equal(allowsWorkspaceOrigin(new URL('https://dialer.example.test:8443'), demo), false)
  assert.equal(allowsWorkspaceOrigin(new URL('https://dialer.example.test.other.test'), demo), false)
  const ipDemo = 'https://203.0.113.7:18081'
  assert.equal(allowsWorkspaceOrigin(new URL(ipDemo), ipDemo), true)
  assert.equal(allowsWorkspaceOrigin(new URL('https://203.0.113.7'), ipDemo), false)
  const transition = `${ipDemo},${demo}:18081`
  assert.equal(allowsWorkspaceOrigin(new URL(ipDemo), transition), true)
  assert.equal(allowsWorkspaceOrigin(new URL(`${demo}:18081`), transition), true)
  assert.equal(allowsWorkspaceOrigin(new URL(demo), transition), false)
})
test('authenticated API client restricts destinations, correlates responses and supplies decoded CSRF only for mutations', async (t) => {
  const previous = ['location', 'document'].map((key) => [
    key,
    Object.getOwnPropertyDescriptor(globalThis, key),
  ])
  Object.defineProperty(globalThis, 'location', { value: { hostname: '127.0.0.1' }, configurable: true })
  Object.defineProperty(globalThis, 'document', {
    value: { cookie: 'XSRF-TOKEN=fixture%2Btoken' },
    configurable: true,
  })
  t.after(() => {
    for (const [key, prop] of previous) {
      if (prop) Object.defineProperty(globalThis, key, prop)
      else delete globalThis[key]
    }
  })
  const req = t.mock.method(globalThis, 'fetch', async (_, options) => {
    assert.equal(options.credentials, 'same-origin')
    assert.equal(options.redirect, 'error')
    assert.equal(options.headers.get('X-XSRF-TOKEN'), options.method === 'POST' ? 'fixture+token' : null)
    const id = randomUUID()
    return Response.json(
      { data: { ok: true }, meta: { request_id: id } },
      { headers: { 'X-Request-ID': id } },
    )
  })
  for (const path of [
    'https://example.invalid/path',
    '/api/v1/private/%2e%2e/root',
    '//example.invalid/path',
    '/api/v1/../../outside',
  ])
    await assert.rejects(apiRequest(path), ApiError)
  assert.equal(req.mock.callCount(), 0)
  await apiRequest('/api/v1/auth/me')
  await apiRequest('/api/v1/auth/logout', { method: 'POST', body: '{}' })
  assert.equal(req.mock.callCount(), 2)
})

test('workspace API handles invalid JSON responses and preserves HTTP error status', async (t) => {
  const previousLocation = Object.getOwnPropertyDescriptor(globalThis, 'location')
  Object.defineProperty(globalThis, 'location', { value: { hostname: '127.0.0.1' }, configurable: true })
  t.after(() => {
    if (previousLocation) Object.defineProperty(globalThis, 'location', previousLocation)
    else delete globalThis.location
  })
  const responses = [
    [200, '{broken response'],
    [200, '"plain text"'],
    [503, '{broken response'],
  ]
  const id = randomUUID()
  const fetch = t.mock.method(globalThis, 'fetch', async () => {
    const [status, body] = responses.shift()
    return new Response(body, { status, headers: { 'Content-Type': 'application/json', 'X-Request-ID': id } })
  })
  for (const status of [0, 0, 503]) {
    await assert.rejects(apiRequest('/api/v1/auth/me'), error =>
      error instanceof ApiError && error.status === status && error.requestId === id && !error.message.includes('broken response'))
  }
  assert.equal(fetch.mock.callCount(), 3)
})
