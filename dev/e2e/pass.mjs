// Live on Base Sepolia: the site pass and the preview, bought by the official, unmodified @x402/fetch agent
// from a local WordPress running this plugin, settled by api-test. Spends test USDC and relayer test ETH.
//
//   dev/local-wp.sh &
//   cd dev/e2e && npm install
//   SELLER_WALLET=0x... ~/bin/p2flux-testkey run <test buyer> -- node pass.mjs   (buyer key in TEST_PRIVATE_KEY)
import { execFileSync } from 'node:child_process'
import { wrapFetchWithPaymentFromConfig, decodePaymentResponseHeader } from '@x402/fetch'
import { ExactEvmScheme, toClientEvmSigner } from '@x402/evm'
import { createPublicClient, http, parseAbi, parseEventLogs } from 'viem'
import { privateKeyToAccount } from 'viem/accounts'
import { baseSepolia } from 'viem/chains'

const SITE = process.env.WP_URL || 'http://localhost:8082'
const PATH = process.env.WP_PATH || `${process.env.HOME}/projects/p2flux_wp_paywall`
const SELLER = process.env.SELLER_WALLET
const USDC = '0x036CbD53842c5426634e7929541eC2318f3dCF7e'
const RELAYER = '0xC6bec1306F4FA2a81e41945f739829DAfD5908EC'

const wp = (...a) => execFileSync('wp', [`--path=${PATH}`, ...a], { encoding: 'utf8', stdio: ['ignore', 'pipe', 'ignore'] }).trim()
const chain = createPublicClient({ chain: baseSepolia, transport: http('https://sepolia.base.org') })
const usdc = (a) => chain.readContract({ address: USDC, abi: parseAbi(['function balanceOf(address) view returns (uint256)']), functionName: 'balanceOf', args: [a] })
const relayerNonce = () => chain.getTransactionCount({ address: RELAYER, blockTag: 'pending' })
const paidAbi = parseAbi(['event Paid(bytes32 indexed ref, address indexed recipient, address indexed token, uint256 net, uint256 fee)'])
const sleep = (ms) => new Promise((r) => setTimeout(r, ms))

// --- the site: real API, paid posts, a 0.10 USDC pass for 1 day, preview on --------------------------
try { wp('option', 'delete', 'p2flux_ap_fake') } catch {}
wp('transient', 'delete', '--all')
wp('option', 'update', 'p2flux_ap_settings', JSON.stringify({ wallet: SELLER, environment: 'test', default_price: '0.05', paid_post_types: ['post'], paid_categories: [], paid_routes: [], api_down: 'refuse', preview: 'yes', pass_price: '0.1', pass_days: 1 }), '--format=json')
const mk = (title, content, excerpt) => {
  const id = wp('post', 'create', '--post_type=post', `--post_title=${title}`, `--post_content=${content}`, `--post_excerpt=${excerpt}`, '--post_status=publish', '--porcelain')
  return { id, url: wp('post', 'url', id) }
}
const posts = [mk('Pass paid 1', 'PASS-SECRET-1', 'What post one is about.'), mk('Pass paid 2', 'PASS-SECRET-2', '')]

const account = privateKeyToAccount(process.env.TEST_PRIVATE_KEY)
let lastSent = null
const recordingFetch = async (input, init) => {
  const h = new Headers(init?.headers ?? (input instanceof Request ? input.headers : undefined))
  if (h.get('payment-signature')) lastSent = h.get('payment-signature')
  return fetch(input, init)
}
const agent = wrapFetchWithPaymentFromConfig(recordingFetch, { schemes: [{ network: 'eip155:84532', client: new ExactEvmScheme(toClientEvmSigner(account, chain)) }] })
const raw = (url, headers = {}) => fetch(url, { headers: { 'user-agent': 'node', ...headers }, redirect: 'manual' })

const results = []
const check = (name, ok, detail) => { results.push(ok); console.log(`${ok ? 'PASS' : 'FAIL'}  ${name}${detail ? '  -- ' + detail : ''}`) }

// 1. Preview: the 402 shows the title and summary and offers the pass; the paid text stays hidden.
{
  const r = await raw(posts[0].url)
  const t = await r.text()
  const b = JSON.parse(t)
  check('1  preview: 402 with title, summary and the pass offer; no paid text',
    r.status === 402 && b.preview?.title === 'Pass paid 1' && b.preview?.summary === 'What post one is about.' &&
      b.pass?.price === '0.1' && b.pass?.days === 1 && !t.includes('PASS-SECRET'),
    `HTTP ${r.status} preview=${JSON.stringify(b.preview)} pass=${JSON.stringify(b.pass)}`)
}

// 2. Buy the pass: 0.10 USDC, seller +0.097, fee 0.003 on chain; a token valid for about a day.
let token = null
{
  const before = await usdc(SELLER)
  const res = await agent(SITE + '/.well-known/x402/pass')
  await res.text()
  token = res.headers.get('p2flux-access-token')
  const expires = Date.parse(res.headers.get('p2flux-access-expires') || '')
  const s = res.headers.get('payment-response') ? decodePaymentResponseHeader(res.headers.get('payment-response')) : null
  let paid = null
  if (s?.transaction) [paid] = parseEventLogs({ abi: paidAbi, eventName: 'Paid', logs: (await chain.waitForTransactionReceipt({ hash: s.transaction })).logs })
  await sleep(3000)
  const gained = (await usdc(SELLER)) - before
  const day = expires - Date.now()
  check('2  agent buys the pass: seller +0.097, fee 0.003 on chain, token for one day',
    res.status === 200 && /^[A-Za-z0-9_-]{43}$/.test(token || '') && paid?.args.net === 97000n && paid?.args.fee === 3000n &&
      paid?.args.recipient.toLowerCase() === SELLER.toLowerCase() && gained === 97000n && day > 23.9 * 3600_000 && day <= 24 * 3600_000 + 60_000,
    `HTTP ${res.status} tx=${s?.transaction} net=${paid?.args.net} fee=${paid?.args.fee} seller +${gained}`)
}

// 3. With the token both paid posts open; nothing is paid or sent on chain.
{
  const n0 = await relayerNonce()
  const rs = await Promise.all(posts.map((p) => raw(p.url, { 'p2flux-access-token': token })))
  const ts = await Promise.all(rs.map((r) => r.text()))
  await sleep(3000)
  const n1 = await relayerNonce()
  check('3  with the pass token both paid posts open; no transaction',
    rs.every((r) => r.status === 200) && ts[0].includes('PASS-SECRET-1') && ts[1].includes('PASS-SECRET-2') && n0 === n1,
    `HTTP ${rs.map((r) => r.status)} relayer txs=${n1 - n0}`)
}

// 4. Without the token, or with a changed one, the posts still ask for payment.
{
  const bad = token.slice(0, -2) + (token.endsWith('AA') ? 'BB' : 'AA')
  const [a, c] = await Promise.all([raw(posts[1].url), raw(posts[1].url, { 'p2flux-access-token': bad })])
  const ts = await Promise.all([a.text(), c.text()])
  check('4  no token or a changed token: 402, no paid text', a.status === 402 && c.status === 402 && !ts.join().includes('PASS-SECRET'), `HTTP ${a.status}+${c.status}`)
}

// 5. The pass payment sent again (the agent lost the answer): the same pass back, nothing sent on chain.
{
  const n0 = await relayerNonce()
  const r = await raw(SITE + '/.well-known/x402/pass', { 'payment-signature': lastSent })
  await r.text()
  await sleep(3000)
  const n1 = await relayerNonce()
  check('5  the same pass payment again: the same token, no transaction',
    r.status === 200 && r.headers.get('p2flux-access-token') === token && n0 === n1, `HTTP ${r.status} relayer txs=${n1 - n0}`)
}

for (const p of posts) wp('post', 'delete', p.id, '--force')
console.log(`\n${results.filter(Boolean).length}/${results.length} passed`)
process.exit(results.every(Boolean) ? 0 : 1)
