/*!
 * <nj-telegram-feed> – Beiträge eines Telegram-Kanals auf der eigenen Website anzeigen.
 * Teil der Nextcloud-App „Telegram-Planer“ (AGPL-3.0-or-later).
 *
 * Einbinden:
 *   <script src="https://cloud.example.org/index.php/apps/telegramplaner/feed/einbetten.js" defer></script>
 *   <nj-telegram-feed src="https://cloud.example.org/index.php/apps/telegramplaner/feed/SCHLUESSEL/json" anzahl="5"></nj-telegram-feed>
 *
 * Attribute: src (Pflicht), anzahl, thema, schema="hell|dunkel|auto", ohne-kopf, titel
 * Farben anpassen per CSS: nj-telegram-feed { --nj-braun: #4a3426; --nj-gold: #a8823a; --nj-creme: #f8f2e7; }
 */
(function () {
	'use strict'
	if (window.customElements === undefined || window.customElements.get('nj-telegram-feed')) {
		return
	}

	const WEEKDAYS = ['Sonntag', 'Montag', 'Dienstag', 'Mittwoch', 'Donnerstag', 'Freitag', 'Samstag']
	const MONTHS = ['Januar', 'Februar', 'März', 'April', 'Mai', 'Juni', 'Juli', 'August', 'September', 'Oktober', 'November', 'Dezember']

	const STYLE = `
		:host {
			--nj-braun: #4a3426;
			--nj-gold: #a8823a;
			--nj-creme: #f8f2e7;
			--nj-text: #2e2219;
			--nj-leise: #7a6552;
			--nj-linie: rgba(168, 130, 58, 0.35);
			--nj-flaeche: var(--nj-creme);
			--nj-radius: 6px;
			display: block;
			font: inherit;
			color: var(--nj-text);
			container-type: inline-size;
		}
		:host([schema="dunkel"]) {
			--nj-text: #f1e8da;
			--nj-leise: #c9b79f;
			--nj-flaeche: #2a1f17;
			--nj-linie: rgba(200, 164, 92, 0.35);
		}
		@media (prefers-color-scheme: dark) {
			:host([schema="auto"]) {
				--nj-text: #f1e8da;
				--nj-leise: #c9b79f;
				--nj-flaeche: #2a1f17;
				--nj-linie: rgba(200, 164, 92, 0.35);
			}
		}
		.rahmen {
			background: var(--nj-flaeche);
			border-radius: var(--nj-radius);
			padding: 20px 22px;
		}
		.kopf {
			display: flex;
			flex-wrap: wrap;
			align-items: baseline;
			justify-content: space-between;
			gap: 4px 16px;
			padding-bottom: 12px;
			border-bottom: 2px solid var(--nj-gold);
		}
		.kopf h2 {
			margin: 0;
			font-size: 1.15em;
			line-height: 1.3;
			color: var(--nj-braun);
		}
		:host([schema="dunkel"]) .kopf h2 { color: var(--nj-gold); }
		.kopf a {
			color: var(--nj-braun);
			font-size: 0.92em;
			text-underline-offset: 3px;
		}
		:host([schema="dunkel"]) .kopf a { color: var(--nj-gold); }
		ol {
			list-style: none;
			margin: 0;
			padding: 0;
		}
		li {
			padding: 18px 0;
			border-bottom: 1px solid var(--nj-linie);
		}
		li:last-child { border-bottom: 0; padding-bottom: 2px; }
		time {
			display: block;
			margin-bottom: 6px;
			font-size: 0.85em;
			color: var(--nj-leise);
		}
		figure {
			margin: 0 0 12px;
		}
		img {
			display: block;
			width: 100%;
			max-height: 420px;
			object-fit: cover;
			border-radius: var(--nj-radius);
			background: var(--nj-linie);
		}
		.text {
			line-height: 1.55;
			overflow-wrap: anywhere;
		}
		.text.gekuerzt {
			display: -webkit-box;
			-webkit-line-clamp: 8;
			-webkit-box-orient: vertical;
			overflow: hidden;
		}
		.text a { color: var(--nj-braun); text-underline-offset: 2px; }
		:host([schema="dunkel"]) .text a { color: var(--nj-gold); }
		.text blockquote {
			margin: 8px 0;
			padding: 2px 0 2px 12px;
			border-left: 3px solid var(--nj-gold);
			color: var(--nj-leise);
		}
		.text pre, .text code {
			font-family: ui-monospace, SFMono-Regular, Menlo, monospace;
			font-size: 0.9em;
		}
		.text pre { white-space: pre-wrap; }
		.spoiler {
			filter: blur(5px);
			cursor: pointer;
			transition: filter 0.2s;
		}
		.spoiler.offen { filter: none; }
		.fuss:empty { display: none; }
		.fuss {
			display: flex;
			flex-wrap: wrap;
			gap: 6px 18px;
			margin-top: 10px;
			font-size: 0.9em;
		}
		button.mehr {
			font: inherit;
			padding: 0;
			border: 0;
			background: none;
			color: var(--nj-braun);
			text-decoration: underline;
			text-underline-offset: 3px;
			cursor: pointer;
		}
		:host([schema="dunkel"]) button.mehr { color: var(--nj-gold); }
		.fuss a { color: var(--nj-leise); text-underline-offset: 3px; }
		a:focus-visible, button:focus-visible, .spoiler:focus-visible {
			outline: 2px solid var(--nj-gold);
			outline-offset: 2px;
			border-radius: 2px;
		}
		.hinweis {
			margin: 14px 0 0;
			color: var(--nj-leise);
		}
		.platzhalter {
			height: 0.9em;
			margin: 10px 0;
			border-radius: 3px;
			background: var(--nj-linie);
			opacity: 0.6;
		}
		.platzhalter.kurz { width: 40%; }
		@container (max-width: 380px) {
			.rahmen { padding: 16px 14px; }
		}
		@media (prefers-reduced-motion: reduce) {
			.spoiler { transition: none; }
		}
	`

	function longDate(iso) {
		const d = new Date(iso)
		if (Number.isNaN(d.getTime())) {
			return ''
		}
		return WEEKDAYS[d.getDay()] + ', ' + d.getDate() + '. ' + MONTHS[d.getMonth()] + ' ' + d.getFullYear()
	}

	function el(tag, attrs, children) {
		const node = document.createElement(tag)
		for (const [k, v] of Object.entries(attrs || {})) {
			if (v !== null && v !== undefined && v !== false) {
				node.setAttribute(k, v === true ? '' : String(v))
			}
		}
		for (const c of children || []) {
			node.append(c)
		}
		return node
	}

	/** Nur die erlaubten Elemente aus dem Feed übernehmen (der Server liefert bereits bereinigtes HTML). */
	function safeHtml(html) {
		const allowed = new Set(['B', 'STRONG', 'I', 'EM', 'U', 'INS', 'S', 'STRIKE', 'DEL', 'A', 'CODE', 'PRE', 'BLOCKQUOTE', 'SPAN', 'BR'])
		const tpl = document.createElement('template')
		tpl.innerHTML = String(html || '')
		const walk = (node) => {
			for (const child of [...node.childNodes]) {
				if (child.nodeType === 1) {
					if (!allowed.has(child.tagName)) {
						child.replaceWith(...child.childNodes)
						continue
					}
					for (const attr of [...child.attributes]) {
						const keep = (child.tagName === 'A' && attr.name === 'href' && /^(https?:|tg:|mailto:)/i.test(attr.value))
							|| (child.tagName === 'SPAN' && attr.name === 'class' && attr.value === 'spoiler')
						if (!keep) {
							child.removeAttribute(attr.name)
						}
					}
					if (child.tagName === 'A') {
						child.setAttribute('rel', 'noopener')
						child.setAttribute('target', '_blank')
					}
					if (child.tagName === 'SPAN' && child.classList.contains('spoiler')) {
						child.setAttribute('tabindex', '0')
						child.setAttribute('role', 'button')
						child.setAttribute('aria-label', 'Verborgenen Text zeigen')
					}
					walk(child)
				} else if (child.nodeType !== 3) {
					child.remove()
				}
			}
		}
		walk(tpl.content)
		return tpl.content
	}

	class NjTelegramFeed extends HTMLElement {
		static get observedAttributes() {
			return ['src', 'anzahl', 'thema']
		}

		constructor() {
			super()
			this.attachShadow({ mode: 'open' })
			this._controller = null
		}

		connectedCallback() {
			this.load()
		}

		disconnectedCallback() {
			this._controller?.abort()
		}

		attributeChangedCallback(name, oldValue, newValue) {
			if (this.isConnected && oldValue !== newValue) {
				this.load()
			}
		}

		frame(children) {
			this.shadowRoot.replaceChildren(el('style', {}, [STYLE]), el('div', { class: 'rahmen', part: 'rahmen' }, children))
		}

		async load() {
			const src = this.getAttribute('src')
			if (!src) {
				this.frame([el('p', { class: 'hinweis' }, ['Für <nj-telegram-feed> fehlt das Attribut „src“.'])])
				return
			}
			this.frame([
				el('div', { class: 'platzhalter kurz' }), el('div', { class: 'platzhalter' }), el('div', { class: 'platzhalter' }),
			])
			this.setAttribute('aria-busy', 'true')
			const url = new URL(src, window.location.href)
			const limit = parseInt(this.getAttribute('anzahl') || '', 10)
			if (limit > 0) {
				url.searchParams.set('limit', String(Math.min(limit, 50)))
			}
			if (this.getAttribute('thema')) {
				url.searchParams.set('thema', this.getAttribute('thema'))
			}
			this._controller?.abort()
			this._controller = new AbortController()
			try {
				const response = await fetch(url.toString(), { signal: this._controller.signal, credentials: 'omit' })
				if (!response.ok) {
					throw new Error('HTTP ' + response.status)
				}
				this.render(await response.json())
			} catch (e) {
				if (e.name === 'AbortError') {
					return
				}
				this.frame([el('p', { class: 'hinweis' }, ['Die Beiträge konnten gerade nicht geladen werden.'])])
			} finally {
				this.removeAttribute('aria-busy')
			}
		}

		render(data) {
			const children = []
			if (!this.hasAttribute('ohne-kopf')) {
				const title = this.getAttribute('titel') || data?.channel?.name || 'Telegram'
				const head = [el('h2', {}, [title])]
				if (data?.channel?.link) {
					head.push(el('a', { href: data.channel.link, rel: 'noopener', target: '_blank' }, ['Kanal in Telegram abonnieren']))
				}
				children.push(el('div', { class: 'kopf', part: 'kopf' }, head))
			}
			const items = Array.isArray(data?.items) ? data.items : []
			if (items.length === 0) {
				children.push(el('p', { class: 'hinweis' }, ['Noch keine Beiträge.']))
				this.frame(children)
				return
			}
			const list = el('ol', { part: 'liste' })
			for (const item of items) {
				const entry = el('li', { part: 'beitrag' })
				entry.append(el('time', { datetime: item.date }, [longDate(item.date)]))
				if (item.image) {
					entry.append(el('figure', {}, [el('img', { src: item.image, alt: '', loading: 'lazy', decoding: 'async' })]))
				}
				const text = el('div', { class: 'text gekuerzt' })
				text.append(safeHtml(item.html))
				entry.append(text)
				const foot = el('div', { class: 'fuss' })
				entry.append(foot)
				if (item.link) {
					foot.append(el('a', { href: item.link, rel: 'noopener', target: '_blank' }, ['In Telegram öffnen']))
				}
				list.append(entry)
				// „Weiterlesen“ nur, wenn der Text wirklich gekürzt ist
				requestAnimationFrame(() => {
					if (text.scrollHeight > text.clientHeight + 2) {
						const more = el('button', { class: 'mehr', type: 'button', 'aria-expanded': 'false' }, ['Weiterlesen'])
						more.addEventListener('click', () => {
							const open = text.classList.toggle('gekuerzt') === false
							more.textContent = open ? 'Weniger anzeigen' : 'Weiterlesen'
							more.setAttribute('aria-expanded', open ? 'true' : 'false')
						})
						foot.prepend(more)
					}
				})
			}
			list.addEventListener('click', (event) => {
				const spoiler = event.target.closest?.('.spoiler')
				if (spoiler) {
					spoiler.classList.add('offen')
				}
			})
			list.addEventListener('keydown', (event) => {
				if ((event.key === 'Enter' || event.key === ' ') && event.target.classList?.contains('spoiler')) {
					event.preventDefault()
					event.target.classList.add('offen')
				}
			})
			children.push(list)
			this.frame(children)
		}
	}

	window.customElements.define('nj-telegram-feed', NjTelegramFeed)
})()
