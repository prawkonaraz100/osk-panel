import { createServer as createSmtpServer } from 'node:net'
import { createServer as createHttpServer } from 'node:http'

if (process.env.OSK_BROWSER_E2E !== '1') {
  throw new Error('Reset mailbox requires explicitly enabled browser E2E runtime.')
}

const recipient = 'browser-reset-owner@example.test'
const host = '127.0.0.1'
const smtpPort = 2526
const httpPort = 8125
let resetLink = null
const diagnostics = { connections: 0, senders: 0, recipients: 0, rejectedRecipients: 0, messages: 0, rejectedMessages: 0, unsupportedCommands: 0 }

function extractLink(rawMessage) {
  const split = rawMessage.indexOf('\r\n\r\n')
  if (split < 0) return null
  const headers = rawMessage.slice(0, split)
  let body = rawMessage.slice(split + 4)
  const encoding = /^Content-Transfer-Encoding:\s*([^\r\n]+)/im.exec(headers)?.[1]?.trim().toLowerCase()
  if (encoding === 'base64') {
    body = Buffer.from(body.replace(/\s/g, ''), 'base64').toString('utf8')
  } else if (encoding === 'quoted-printable') {
    body = body.replace(/=\r?\n/g, '').replace(/=([0-9A-F]{2})/gi, (_, hex) => String.fromCharCode(Number.parseInt(hex, 16)))
  }
  const links = body.match(/http:\/\/127\.0\.0\.1:8123\/reset-password\?token=[A-Za-z0-9_-]{43}(?![A-Za-z0-9_-])/g) ?? []
  return links.length === 1 ? links[0] : null
}

const smtp = createSmtpServer(socket => {
  diagnostics.connections++
  let buffer = ''
  let fromAccepted = false
  let toAccepted = false
  let collecting = false
  let lines = []
  const reply = (code, text) => socket.write(code + ' ' + text + '\r\n')
  const reset = () => { fromAccepted = false; toAccepted = false; collecting = false; lines = [] }
  socket.setTimeout(5000, () => socket.destroy())
  socket.on('error', () => socket.destroy())
  socket.setEncoding('utf8')
  reply(220, 'Local browser test mailbox')
  socket.on('data', chunk => {
    buffer += chunk
    if (buffer.length > 65536) return socket.destroy()
    let end
    while ((end = buffer.indexOf('\r\n')) >= 0) {
      const line = buffer.slice(0, end)
      buffer = buffer.slice(end + 2)
      if (collecting) {
        if (line === '.') {
          diagnostics.messages++
          const link = extractLink(lines.join('\r\n'))
          reset()
          if (link === null || resetLink !== null) { diagnostics.rejectedMessages++; reply(554, 'Unexpected test message') }
          else { resetLink = link; reply(250, 'Accepted') }
        } else {
          lines.push(line.startsWith('..') ? line.slice(1) : line)
          if (lines.length > 256) return socket.destroy()
        }
      } else if (/^(EHLO|HELO)\s/i.test(line)) {
        reset(); reply(250, 'localhost')
      } else if (/^MAIL FROM:/i.test(line)) {
        reset(); fromAccepted = true; diagnostics.senders++; reply(250, 'Sender accepted')
      } else if (/^RCPT TO:/i.test(line)) {
        const address = /^RCPT TO:\s*<([^>]+)>/i.exec(line)?.[1]?.toLowerCase()
        if (fromAccepted && address === recipient && !toAccepted) { toAccepted = true; diagnostics.recipients++; reply(250, 'Recipient accepted') }
        else { diagnostics.rejectedRecipients++; reply(550, 'Only the synthetic reset recipient is allowed') }
      } else if (line.toUpperCase() === 'DATA' && toAccepted) {
        collecting = true; reply(354, 'End with a dot')
      } else if (line.toUpperCase() === 'RSET') {
        reset(); reply(250, 'Reset')
      } else if (line.toUpperCase() === 'NOOP') {
        reply(250, 'OK')
      } else if (line.toUpperCase() === 'QUIT') {
        reply(221, 'Bye'); socket.end()
      } else { diagnostics.unsupportedCommands++; reply(502, 'Unsupported command') }
    }
  })
})

// Mail and one-time link never leave process memory except the isolated browser test.
// No app routes, persistent mailbox or mail logging.
const http = createHttpServer((request, response) => {
  response.setHeader('Cache-Control', 'no-store')
  response.setHeader('Content-Type', 'text/plain; charset=utf-8')
  if (request.method === 'GET' && request.url === '/health') {
    response.end('ready')
  } else if (request.method === 'GET' && request.url === '/diagnostics') {
    response.setHeader('Content-Type', 'application/json')
    response.end(JSON.stringify(diagnostics))
  } else if (request.method === 'GET' && request.url === '/reset-link' && resetLink !== null) {
    const link = resetLink
    resetLink = null
    response.end(link)
  } else {
    response.writeHead(404).end('Not found')
  }
})

smtp.listen(smtpPort, host, () => http.listen(httpPort, host))
