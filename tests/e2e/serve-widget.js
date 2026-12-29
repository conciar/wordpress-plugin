// Serves the widget; every address that is not a file is the widget's own page.
import { createServer } from 'node:http'
import { readFile } from 'node:fs/promises'
import { extname, join, normalize } from 'node:path'

const root = join(import.meta.dirname, 'local/widget')
const types = { '.html': 'text/html', '.js': 'text/javascript', '.css': 'text/css', '.json': 'application/json', '.svg': 'image/svg+xml' }

createServer(async (request, response) => {
  const path = normalize(new URL(request.url, 'http://localhost').pathname)
  let file = join(root, path)
  let body = await readFile(file).catch(() => null)
  if (!body) body = await readFile((file = join(root, 'index.html')))
  response.writeHead(200, { 'Content-Type': types[extname(file)] ?? 'application/octet-stream' }).end(body)
}).listen(process.env.WIDGET_PORT ?? 8097, '127.0.0.1')
