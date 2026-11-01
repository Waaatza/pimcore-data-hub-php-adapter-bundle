import fs from 'node:fs'
import path from 'node:path'
import ts from 'typescript'

// Checks that German and English translations have the same keys and placeholders, and that every
// t('…') key used in the UI exists, including keys built from the API's dynamic values.
const root = path.resolve(import.meta.dirname, '../..')
const read = language => {
  const entries = new Map()
  for (const line of fs.readFileSync(`${root}/translations/studio.${language}.yaml`, 'utf8').split('\n')) {
    if (line.trim() === '' || line.startsWith('#')) continue
    const separator = line.indexOf(':')
    if (separator < 0) throw new Error(`Invalid translation line: ${line}`)
    const key = line.slice(0, separator)
    const raw = line.slice(separator + 1).trim()
    if (entries.has(key)) throw new Error(`Duplicate ${language} key: ${key}`)
    const value = raw.startsWith('"') ? JSON.parse(raw) : raw
    if (value === '') throw new Error(`Empty ${language} translation: ${key}`)
    entries.set(key, value)
  }
  return entries
}
const de = read('de')
const en = read('en')
const placeholders = value => [...value.matchAll(/\{\{\s*(\w+)\s*\}\}/g)].map(match => match[1]).sort().join(',')
for (const key of new Set([...de.keys(), ...en.keys()])) {
  if (!de.has(key) || !en.has(key)) throw new Error(`Missing translation: ${key}`)
  if (placeholders(de.get(key)) !== placeholders(en.get(key))) throw new Error(`Placeholder mismatch: ${key}`)
}

let count = 0
const source = `${root}/assets/js/src`
for (const filename of fs.readdirSync(source).filter(name => name.endsWith('.tsx') || name.endsWith('.ts'))) {
  const file = `${source}/${filename}`
  const ast = ts.createSourceFile(file, fs.readFileSync(file, 'utf8'), ts.ScriptTarget.Latest, true, ts.ScriptKind.TSX)
  const visit = node => {
    if (ts.isCallExpression(node) && node.expression.getText(ast) === 't' && ts.isStringLiteral(node.arguments[0])) {
      if (!en.has(node.arguments[0].text)) throw new Error(`Missing UI translation: ${node.arguments[0].text} in ${filename}`)
      count++
    }
    ts.forEachChild(node, visit)
  }
  visit(ast)
}

for (const [prefix, values] of Object.entries({
  status: ['queued', 'running', 'succeeded', 'failed'],
  trigger: ['manual', 'http', 'schedule'],
  auth: ['none', 'api_key', 'bearer', 'basic', 'oauth2_client_credentials'],
  'clients-secret': ['api_key', 'bearer', 'basic', 'oauth2_client_credentials']
})) {
  for (const value of values) {
    const key = `data-hub-php-adapter.${prefix}.${value}`
    if (!en.has(key)) throw new Error(`Missing dynamic UI translation: ${key}`)
  }
}
if (!en.has('data-hub.adapter.php')) throw new Error('Missing adapter name translation: data-hub.adapter.php')

console.log(`English/German translation parity, interpolation and ${count} UI references checked.`)
