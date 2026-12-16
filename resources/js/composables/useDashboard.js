import i18n from '@/i18n'

const locale = () => {
  const current = i18n.global.locale?.value ?? i18n.global.locale

  return current === 'fr' ? 'fr-FR' : 'en-GB'
}

const t = (...args) => i18n.global.t(...args)
const count = (key, n) => i18n.global.tc(key, n, { n: formatNumber(n) })

const formatNumber = value => new Intl.NumberFormat(locale()).format(Number(value) || 0)

// Date-only strings are calendar days, so they are read as local time to avoid a timezone shift.
const parseDate = value => {
  if (!value) return null

  const date = new Date(/^\d{4}-\d{2}-\d{2}$/.test(value) ? `${value}T00:00:00` : value)

  return Number.isNaN(date.getTime()) ? null : date
}

const formatDate = value =>
  parseDate(value)?.toLocaleDateString(locale(), { day: '2-digit', month: 'short', year: 'numeric' }) ?? '-'

const formatMonth = key =>
  parseDate(`${key}-01`)?.toLocaleDateString(locale(), { month: 'short', year: '2-digit' }) ?? key

const formatToday = () =>
  new Date().toLocaleDateString(locale(), { weekday: 'long', day: 'numeric', month: 'long', year: 'numeric' })

const toPercent = value => Math.round(Math.min(Math.max(Number(value) || 0, 0), 100))

const share = (value, total) => (Number(total) ? toPercent((Number(value || 0) / Number(total)) * 100) : 0)

const initials = name =>
  String(name || '?').split(/\s+/).filter(Boolean).slice(0, 2).map(word => word[0].toUpperCase()).join('')

const STATUSES = {
  pending: { key: 'dash-status-pending', tone: 'warning' },
  approved: { key: 'dash-status-approved', tone: 'success' },
  rejected: { key: 'dash-status-rejected', tone: 'danger' },
  not_started: { key: 'dash-status-not_started', tone: 'neutral' },
  in_progress: { key: 'dash-status-in_progress', tone: 'active' },
  completed: { key: 'dash-status-completed', tone: 'success' },
  expired: { key: 'dash-status-expired', tone: 'danger' },
  active: { key: 'dash-status-active', tone: 'success' },
  inactive: { key: 'dash-status-inactive', tone: 'neutral' },
}

const statusLabel = status => (STATUSES[status] ? t(STATUSES[status].key) : status || '-')
const statusTone = status => STATUSES[status]?.tone ?? 'neutral'

export function useDashboard() {
  return {
    t, count, formatNumber, formatDate, formatMonth, formatToday,
    toPercent, share, initials, statusLabel, statusTone,
  }
}
