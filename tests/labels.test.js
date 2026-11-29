import { describe, it, expect } from 'vitest'
import { makeLabeler, truncateText } from '../src/composables/labels'

const schema = {
  labels: { 'g_persona/prov': 'Provincia', nombre: 'Nombre completo de la persona' },
  options: { 'g_persona/prov': { 1: 'Azua', 2: 'Barahona' }, temas: { a: 'Agua', s: 'Salud' } },
  multi: ['temas'],
}

describe('truncateText', () => {
  it('deja intactos los textos cortos y los límites nulos', () => {
    expect(truncateText('hola', 10)).toBe('hola')
    expect(truncateText('hola mundo', 0)).toBe('hola mundo')
    expect(truncateText(null, 5)).toBe('')
  })
  it('acorta con «…» sin dejar espacio colgando', () => {
    expect(truncateText('hola mundo', 5)).toBe('hola…')
  })
})

describe('makeLabeler', () => {
  it('en modo raw devuelve claves y valores crudos', () => {
    const l = makeLabeler(schema, 'raw')
    expect(l.on).toBe(false)
    expect(l.label('g_persona/prov')).toBe('g_persona/prov')
    expect(l.value('g_persona/prov', '1')).toBe('1')
    expect(l.value('x', { a: 1 })).toBe('{"a":1}')
  })
  it('sin esquema se comporta como raw aunque el modo sea labels', () => {
    expect(makeLabeler(null, 'labels').on).toBe(false)
  })
  it('traduce etiquetas y códigos de opción', () => {
    const l = makeLabeler(schema, 'labels')
    expect(l.label('g_persona/prov')).toBe('Provincia')
    expect(l.value('g_persona/prov', '2')).toBe('Barahona')
    expect(l.value('g_persona/prov', '9')).toBe('9') // código desconocido → crudo
    expect(l.hasLabel('nombre')).toBe(true)
    expect(l.hasLabel('otra')).toBe(false)
  })
  it('cae al nombre hoja cuando la clave lleva ruta de grupo', () => {
    const l = makeLabeler(schema, 'labels')
    expect(l.label('grupo/nombre')).toBe('Nombre completo de la persona')
    expect(l.isMulti('grupo/temas')).toBe(true)
  })
  it('mapea cada código de un select_multiple', () => {
    const l = makeLabeler(schema, 'labels')
    expect(l.value('temas', 'a s')).toBe('Agua, Salud')
    expect(l.value('temas', 'a zz')).toBe('Agua, zz')
    expect(l.value('temas', '')).toBe('')
  })
  it('acorta la etiqueta mostrada pero conserva la completa', () => {
    const l = makeLabeler(schema, 'labels', { enabled: true, chars: 6 })
    expect(l.label('nombre')).toBe('Nombre…')
    expect(l.fullLabel('nombre')).toBe('Nombre completo de la persona')
    expect(l.truncating).toBe(true)
  })
})
