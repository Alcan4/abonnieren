// Bundles the two scripts and writes the translations in the formats Nextcloud reads.
import { build } from 'esbuild'
import { readFile, writeFile } from 'node:fs/promises'

await build({
	entryPoints: { 'filebell-files': 'src/files.js', 'filebell-page': 'src/page.js' },
	outdir: 'js',
	bundle: true,
	minify: true,
	format: 'iife',
	target: 'es2022',
	legalComments: 'linked',
	loader: { '.svg': 'text' },
	// These libraries look for a debug flag of the Node.js build tools.
	define: { 'process.env.NODE_ENV': '"production"', 'process.env.NODE_DEBUG': 'undefined' },
})

// German accounts use de (informal) or de_DE (formal). Our texts work for both.
const de = JSON.parse(await readFile('src/de.json', 'utf8'))
const pluralForm = 'nplurals=2; plural=(n != 1);'
for (const language of ['de', 'de_DE']) {
	await writeFile(`l10n/${language}.json`, JSON.stringify({ translations: de, pluralForm }, null, '\t') + '\n')
	await writeFile(`l10n/${language}.js`, `OC.L10N.register("filebell", ${JSON.stringify(de, null, '\t')}, "${pluralForm}");\n`)
}
