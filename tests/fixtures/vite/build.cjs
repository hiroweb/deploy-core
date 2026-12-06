const fs = require('node:fs')

async function build() {
  const { build } = await import('vite')
  const content = fs.readFileSync('modules/content/content.txt', 'utf8')
  await build({
    configFile: false,
    define: { PINNED_CONTENT: JSON.stringify(content) },
    build: {
      outDir: process.argv[2],
      manifest: 'manifest.json',
      emptyOutDir: true,
      rollupOptions: { input: 'entry.js' },
    },
  })
}

build().catch(error => {
  console.error(error)
  process.exitCode = 1
})
