// SPDX-License-Identifier: AGPL-3.0-or-later
// The personal settings page of AI in Talk: the person's own sign-ins to engines (PersonalController).
(function () {
	'use strict'
	const APP = 'talk_ai'
	const t = (text, vars) => (window.t ? window.t(APP, text, vars) : text)
	const url = (path) => OC.generateUrl('/apps/' + APP + path)
	const root = document.getElementById('talk-ai-personal-engines')
	if (!root) {
		return
	}
	const el = (tag, props = {}, ...children) => {
		const node = Object.assign(document.createElement(tag), props)
		children.forEach((c) => node.append(c instanceof Node ? c : document.createTextNode(String(c ?? ''))))
		return node
	}
	const LABELS = {
		'antigravity-cli': t('Gemini with your Google account (Antigravity)'),
		'claude-cli': t('Claude with your Claude subscription (Claude Code)'),
		'codex-cli': t('ChatGPT with your ChatGPT subscription (Codex)'),
		'vibe-cli': t('Mistral with your own API key (Mistral Vibe)'),
	}
	const ERRORS = {
		busy: t('Another sign-in of yours is running: finish or cancel it first.'),
		'signed-in': t('You are signed in already.'),
		'bad-code': t('That is no code: paste it as the page shows it, without spaces.'),
		'not-waiting': t('The sign-in is not waiting for a code any more; start again.'),
		'not-offered': t('Your administrator does not offer this sign-in.'),
		'bad-key': t('That is no API key: paste it as Mistral shows it, without spaces.'),
	}
	const REASONS = {
		expired: t('The sign-in took too long and was ended.'),
		cancelled: t('The sign-in was cancelled.'),
	}
	const when = (seconds) => (seconds > 0 ? new Date(seconds * 1000).toLocaleString() : t('never'))
	const notes = {}
	let timer = null

	const send = async (method, path, body) => {
		let response
		let json = {}
		try {
			response = await fetch(url(path), {
				method, headers: { 'Content-Type': 'application/json', requesttoken: OC.requestToken }, body: body === undefined ? undefined : JSON.stringify(body),
			})
			json = await response.json()
		} catch (e) {
			return { ok: false, status: 0, json: {} }
		}
		return { ok: response.ok, status: response.status, json }
	}
	const errorText = (r) => (r.status === 429
		? t('Too many tries: wait a few minutes.')
		: ERRORS[r.json.error] || t('The server could not start the sign-in; tell your administrator.'))

	async function act(engine, method, path, body) {
		notes[engine] = t('Please wait …')
		render()
		const r = await send(method, path, body)
		notes[engine] = r.ok ? '' : errorText(r)
		await load()
	}

	function box(status) {
		const engine = status.engine
		const name = LABELS[engine] || engine
		const container = el('section', { className: 'talk-ai-login' }, el('h3', {}, name))
		const say = (...children) => container.append(el('p', { role: 'status' }, ...children))
		const button = (label, onClick, primary = false) => {
			const b = el('button', { type: 'button', className: primary ? 'primary' : '' }, label)
			b.addEventListener('click', onClick)
			return b
		}
		const cancel = button(t('Cancel'), () => act(engine, 'POST', '/personal/logins/' + engine + '/cancel'))
		switch (status.state) {
		case 'signed-in':
			if (status.kind === 'key') {
				say(t('Your API key is saved.'))
			} else {
				say(status.account ? t('Signed in as {account}.', { account: status.account }) : t('Signed in.'))
			}
			say(t('Since {since}; last used {used}.', { since: when(status.since), used: when(status.used) }))
			container.append(el('p', {}, button(t('Sign out'), () => {
				if (window.confirm(t('Sign out? Your sign-in is removed from this server.'))) {
					act(engine, 'DELETE', '/personal/logins/' + engine)
				}
			})))
			break
		case 'starting':
			say(t('Starting the sign-in …'))
			container.append(el('p', {}, cancel))
			break
		case 'waiting':
		case 'checking': {
			if (status.url.startsWith('https://')) {
				say(t('1. Open this link and sign in with the account of your subscription:'), el('br'),
					el('a', { href: status.url, target: '_blank', rel: 'noopener noreferrer', className: 'talk-ai-link' }, status.url))
			}
			if (status.code) {
				say(t('Enter this code there:'), ' ', el('code', {}, status.code))
			}
			if (status.input) {
				const id = 'talk-ai-code-' + engine
				const input = el('input', { id, type: 'text', autocomplete: 'off', spellcheck: false })
				const submit = button(t('Send the code'), () => {
					if (input.value.trim()) {
						act(engine, 'PUT', '/personal/logins/' + engine + '/code', { code: input.value.trim() })
					}
				}, true)
				input.addEventListener('keydown', (event) => {
					if (event.key === 'Enter') {
						submit.click()
					}
				})
				container.append(el('p', {}, el('label', { htmlFor: id }, t('2. Paste the code the page shows you (or the address of the page you land on):')), el('br'), input, ' ', submit))
			}
			if (!status.input) {
				say(t('Once you have signed in there, this page notices by itself.'))
			}
			if (status.state === 'checking') {
				say(t('Checking the code …'))
			}
			if (status.deadline > 0) {
				say(t('The sign-in ends at {time} unless finished.', { time: new Date(status.deadline * 1000).toLocaleTimeString() }))
			}
			container.append(el('p', {}, cancel))
			break
		}
		default:
			if (status.kind === 'key') {
				const id = 'talk-ai-code-' + engine
				const input = el('input', { id, type: 'password', autocomplete: 'off', spellcheck: false })
				const save = button(t('Save the key'), () => {
					if (input.value.trim()) {
						act(engine, 'PUT', '/personal/logins/' + engine + '/key', { key: input.value.trim() })
					}
				}, true)
				say(t('Not signed in: the bot answers you as your administrator set it up.'))
				container.append(el('p', {}, el('label', { htmlFor: id }, t('Your {provider} API key (from your account\'s console):', { provider: status.provider })), el('br'), input, ' ', save))
				break
			}
			if (status.state === 'failed') {
				say(el('span', { className: 'talk-ai-error' }, REASONS[status.reason] || t('The sign-in did not work.')))
			} else {
				say(t('Not signed in: the bot answers you as your administrator set it up.'))
			}
			container.append(el('p', {}, button(t('Sign in with your {provider} account', { provider: status.provider || name }),
				() => act(engine, 'POST', '/personal/logins/' + engine), true)))
		}
		if (notes[engine]) {
			container.append(el('p', { className: 'talk-ai-error', role: 'alert' }, notes[engine]))
		}
		return container
	}

	let current = []
	function render() {
		// A code being typed is not thrown away by a refresh.
		const typing = document.activeElement && document.activeElement.id && document.activeElement.id.startsWith('talk-ai-code-')
		if (typing) {
			return
		}
		root.replaceChildren(...(current.length ? current.map(box) : [el('p', {}, t('No sign-in is offered here.'))]))
	}

	async function load() {
		const r = await send('GET', '/personal/logins')
		if (!r.ok) {
			root.replaceChildren(el('p', { className: 'talk-ai-error' }, t('The sign-ins could not be loaded.')))
			return
		}
		current = r.json.engines || []
		render()
		clearTimeout(timer)
		// While a sign-in runs, its state is asked for every two seconds.
		if (current.some((s) => ['starting', 'waiting', 'checking'].includes(s.state))) {
			timer = setTimeout(load, 2000)
		}
	}

	load()
})()
