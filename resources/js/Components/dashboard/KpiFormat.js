import i18n from '@/i18n'

const isFrench = () => (i18n.global.locale?.value ?? i18n.global.locale) === 'fr'

const hasValue = value => value !== null && value !== undefined && value !== ''

const format = (value, options) =>
  new Intl.NumberFormat(isFrench() ? 'fr-FR' : 'en-GB', { maximumFractionDigits: 1, ...options }).format(value)

const formatDecimal = value => format(Number(value) || 0)
const formatRate = value => format((Number(value) || 0) / 100, { style: 'percent' })

const round = value => Math.round((Number(value) || 0) * 10) / 10

// Subtracting the rounded values keeps the change consistent with the two figures on screen.
const difference = (value, previous) => round(round(value) - round(previous))

// French keeps the singular below 2, and decimals are possible, so the message form is picked here.
const pluralize = (key, value, params = {}) => {
  const number = Math.abs(Number(value) || 0)
  const form = number === 0 ? 0 : (isFrench() ? number < 2 : number === 1) ? 1 : 2

  return i18n.global.tc(key, form, { ...params, n: formatDecimal(number) })
}

const formatFullMonth = key => {
  const date = new Date(`${key}-01T00:00:00`)

  return Number.isNaN(date.getTime())
    ? String(key)
    : date.toLocaleDateString(isFrench() ? 'fr-FR' : 'en-GB', { month: 'long', year: 'numeric' })
}

// Long periods would crowd the axis, so every second or fourth month is labelled, counted from the latest.
const axisLabels = labels => {
  const step = labels.length <= 7 ? 1 : labels.length <= 13 ? 2 : 4

  return labels.map((label, index) => ((labels.length - 1 - index) % step ? '' : label.split(' ')))
}

export const currentLanguage = () => i18n.global.locale?.value ?? i18n.global.locale

export function useKpiFormat() {
  return { hasValue, formatDecimal, formatRate, formatFullMonth, difference, pluralize, axisLabels }
}
