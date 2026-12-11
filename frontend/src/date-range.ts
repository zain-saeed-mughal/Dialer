export type DatePreset = 'today' | 'yesterday' | 'this-week' | 'last-week' | 'this-month' | '7d' | '14d' | '1m' | 'all' | 'custom'
/** Custom days are local calendar days written as YYYY-MM-DD. */
export type DateChoice = { preset: DatePreset; from: string; to: string }
export type DateBounds = { from?: Date; until?: Date }

export const todayChoice: DateChoice = { preset: 'today', from: '', to: '' }
export const allTimeChoice: DateChoice = { preset: 'all', from: '', to: '' }

export const presetNames: Record<DatePreset, string> = {
  today: 'Today',
  yesterday: 'Yesterday',
  'this-week': 'This week',
  'last-week': 'Last week',
  'this-month': 'This month',
  '7d': 'Last 7 days',
  '14d': 'Last 14 days',
  '1m': 'Last month',
  all: 'All time',
  custom: 'Custom range',
}
export const presets: DatePreset[] = ['today', 'yesterday', '7d', '14d', '1m', 'all', 'custom']
export type CalendarPreset = Exclude<DatePreset, 'all' | 'custom'>
export const calendarPresets: CalendarPreset[] = ['today', 'yesterday', '7d', '14d', '1m']

const pad = (value: number) => String(value).padStart(2, '0')
export const dayText = (date: Date) => `${date.getFullYear()}-${pad(date.getMonth() + 1)}-${pad(date.getDate())}`

/** First and last calendar day of a preset, counted back from the given day. */
export function presetDays(preset: CalendarPreset, today: string): { from: string; to: string } {
  const [year = 0, month = 1, day = 1] = today.split('-').map(Number)
  const shift = (days: number) => new Date(Date.UTC(year, month - 1, day + days)).toISOString().slice(0, 10)
  if (preset === 'today') return { from: today, to: today }
  if (preset === 'yesterday') return { from: shift(-1), to: shift(-1) }
  if (preset === 'this-week' || preset === 'last-week') {
    const weekday = new Date(Date.UTC(year, month - 1, day)).getUTCDay()
    const monday = -((weekday + 6) % 7) - (preset === 'last-week' ? 7 : 0)
    return { from: shift(monday), to: shift(monday + 6) }
  }
  if (preset === 'this-month') return { from: today.slice(0, 8) + '01', to: today }
  if (preset === '7d') return { from: shift(-6), to: today }
  if (preset === '14d') return { from: shift(-13), to: today }
  // The complete previous calendar month, including its final day.
  const end = new Date(Date.UTC(year, month - 1, 0))
  const start = new Date(Date.UTC(year, month - 2, 1))
  return { from: start.toISOString().slice(0, 10), to: end.toISOString().slice(0, 10) }
}

const localStart = (text: string, addDays = 0) => {
  const [year = 0, month = 1, day = 1] = text.split('-').map(Number)
  return new Date(year, month - 1, day + addDays)
}

/** Local-time instants for a choice. The end is exclusive. */
export function dayBounds(choice: DateChoice, now = new Date()): DateBounds {
  if (choice.preset === 'all') return {}
  const days = choice.preset === 'custom' ? choice : presetDays(choice.preset, dayText(now))
  return {
    from: days.from ? localStart(days.from) : undefined,
    until: days.to ? localStart(days.to, 1) : undefined,
  }
}

export function inBounds(value: string | null | undefined, bounds: DateBounds) {
  if (!bounds.from && !bounds.until) return true
  if (!value) return false
  // Database timestamps may arrive as "2026-12-05 04:00:00+00".
  const time = new Date(value.replace(' ', 'T').replace(/([+-]\d{2})$/, '$1:00')).valueOf()
  if (Number.isNaN(time)) return false
  return (!bounds.from || time >= bounds.from.valueOf()) && (!bounds.until || time < bounds.until.valueOf())
}

/** Adds the window to a list URL as UTC from/to query parameters. */
export function windowUrl(url: string, choice: DateChoice, now = new Date()) {
  const { from, until } = dayBounds(choice, now)
  if (!from && !until) return url
  const instant = (date: Date) => date.toISOString().slice(0, 19) + 'Z'
  const start = from ?? new Date(Date.UTC(1970, 0, 1))
  const end = until ?? new Date(Date.UTC(2100, 0, 1))
  return `${url}${url.includes('?') ? '&' : '?'}from=${encodeURIComponent(instant(start))}&to=${encodeURIComponent(instant(end))}`
}

const shortDay = new Intl.DateTimeFormat('en', { month: 'short', day: 'numeric', timeZone: 'UTC' })
export function rangeText(from: string, to: string) {
  const format = (text: string) => shortDay.format(new Date(text + 'T00:00:00Z'))
  return from === to ? format(from) : `${format(from)} – ${format(to)}`
}

export function optionLabel(preset: DatePreset, today: string) {
  if (preset === 'all' || preset === 'custom') return presetNames[preset]
  const days = presetDays(preset, today)
  return `${presetNames[preset]} · ${rangeText(days.from, days.to)}`
}
