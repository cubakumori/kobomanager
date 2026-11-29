import { describe, it, expect } from 'vitest'
import { fmtDuration, isDerivedCol, DERIVED_TABLE_COLS } from '../src/composables/derived'

describe('fmtDuration', () => {
  it.each([
    [null, '—'], [undefined, '—'], [0, '0 s'], [45, '45 s'], [60, '1 min'], [95, '1 min 35 s'],
    [3600, '1 h'], [3900, '1 h 5 min'], [7260, '2 h 1 min'],
  ])('%s → %s', (s, out) => {
    expect(fmtDuration(s)).toBe(out)
  })
})

describe('isDerivedCol', () => {
  it('reconoce solo las columnas con prefijo @', () => {
    for (const c of DERIVED_TABLE_COLS) expect(isDerivedCol(c)).toBe(true)
    expect(isDerivedCol('nombre')).toBe(false)
    expect(isDerivedCol(null)).toBe(false)
  })
})
