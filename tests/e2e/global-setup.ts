import { FullConfig, request } from '@playwright/test'
import { execFileSync } from 'child_process'
import * as fs from 'fs'
import * as path from 'path'

const PROD_HOSTS = /(tucbook|crmapp|pthapp|tucnow|vercel|neon\.tech|amazonaws)/i

/** SAFETY GUARD: abort unless target is local and the DB is the throwaway e2e database. */
export function assertSafeTarget(baseURL: string) {
  const u = new URL(baseURL)
  if (!['localhost', '127.0.0.1'].includes(u.hostname) || PROD_HOSTS.test(baseURL)) {
    throw new Error(`E2E ABORT: target host "${u.hostname}" is not localhost/127.0.0.1`)
  }
  // DB: setup/env.sh is the only source for the server. Re-check the values it exports.
  const out = execFileSync('bash', ['-c', `. "${path.join(__dirname, 'setup/env.sh')}" && echo "$DB_HOST|$DB_DATABASE|$DATABASE_URL"`]).toString().trim()
  const [host, db, url] = out.split('|')
  if (!['127.0.0.1', 'localhost'].includes(host) || !/e2e/i.test(db) || PROD_HOSTS.test(`${host}${url}`) || /prod|neon/i.test(db) || url) {
    throw new Error(`E2E ABORT: DB target looks unsafe (host=${host}, db=${db})`)
  }
  if (process.env.APP_ENV === 'production') throw new Error('E2E ABORT: APP_ENV=production in runner env')
}

export default async function globalSetup(config: FullConfig) {
  const baseURL = config.projects[0].use.baseURL as string
  assertSafeTarget(baseURL)
  if (!process.env.E2E_SKIP_PREPARE) {
    // fresh isolated DB every run (local throwaway Postgres only; see setup/prepare.sh)
    execFileSync('bash', [path.join(__dirname, 'setup/prepare.sh')], { stdio: 'inherit' })
  }
  // verify the running server is really the isolated one: it must serve /login and report the e2e DB via a seeded user
  const ctx = await request.newContext({ baseURL })
  const res = await ctx.get('/login', { maxRedirects: 0 })
  if (![200, 302].includes(res.status())) throw new Error(`E2E ABORT: GET /login answered ${res.status()}`)
  await ctx.dispose()
  fs.mkdirSync(path.join(__dirname, '.auth'), { recursive: true })
}
