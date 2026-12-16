let sequence = 0

export const useId = prefix => `${prefix}-${++sequence}`
