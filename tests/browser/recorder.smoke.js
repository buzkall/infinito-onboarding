const { chromium } = require('playwright')
const path = require('path')
;(async () => {
  const browser = await chromium.launch({ args: ['--no-sandbox'] })
  const page = await browser.newPage()
  const errors = []
  page.on('pageerror', (e) => errors.push('PAGEERROR ' + e.message))
  page.on('console', (m) => { if (m.type() === 'error') errors.push(m.text()) })
  await page.goto('file://' + path.join(__dirname, 'recorder.html'))
  await page.waitForFunction(() => window.InfinitoOnboarding?.captureTarget && window.Alpine)

  const scoring = await page.evaluate(() => {
    const c = window.InfinitoOnboarding.captureTarget
    return {
      dataTour: c(document.querySelector('#btn-tour')),
      id: c(document.querySelector('#data\\.email')),
      wireKey: c(document.querySelector('.inner')),
      deep: c(document.querySelectorAll('.deep')[1]),
      generated: c(document.querySelector('.generated')),
      widget: c(document.querySelector('.widget-content')),
      stat: c(document.querySelector('.stat-b')),
      nav: c(document.querySelector('.nav-posts')),
      topbarLink: c(document.querySelector('.topbar-reports')),
      fieldInput: c(document.querySelector('.name-input')),
    }
  })
  console.log('scoring', JSON.stringify(scoring, null, 1))

  const expectations = [
    ['dataTour', 'data-tour', 'green'],
    ['id', 'id', 'green'],
    ['wireKey', 'inside-wire:key', 'amber'],
    ['deep', 'inside-id', 'red'],
    ['widget', 'livewire-component', 'green'],
    ['stat', 'inside-livewire-component', 'amber'],
    ['nav', 'href', 'amber'],
    ['topbarLink', 'inside-livewire-component', 'amber'],
    ['fieldInput', 'data-tour', 'green'],
  ]
  const failures = expectations
    .filter(([name, strategy, score]) => scoring[name]?.strategy !== strategy || scoring[name]?.score !== score)
    .map(([name, strategy, score]) => `${name}: expected ${strategy}/${score}, got ${scoring[name]?.strategy}/${scoring[name]?.score} (${scoring[name]?.selector})`)
  const accented = await page.evaluate(() => {
    const item = document.createElement('li')
    item.className = 'fi-topbar-item'
    item.innerHTML = '<a href="/admin/configuration">Configuració</a>'
    document.body.appendChild(item)
    const described = window.InfinitoOnboarding.describeComponent(item.firstChild)
    item.remove()
    return described
  })
  console.log('accented', JSON.stringify(accented))
  if (accented.kind !== 'navigation item' || !accented.example.includes("tourTarget('configuracio')")) failures.push(`hint: expected a topbar navigation item keyed configuracio, got ${JSON.stringify(accented)}`)
  if (!scoring.topbarLink.selector.endsWith('a[href$="/admin/reports"]')) failures.push(`topbarLink: expected the link's own href under the topbar, got ${scoring.topbarLink.selector}`)
  if (scoring.widget.selector.includes('fi-main-content')) failures.push('widget: resolved to the <main> container')
  for (const [name, result] of Object.entries(scoring)) {
    if (result.selector.includes('lw-') || result.selector.includes('abcdefghijABCDEFGHIJ')) failures.push(`${name}: uses a generated Livewire key or id (${result.selector})`)
  }

  // ArrowUp climbs from the stat card to its parent, ArrowDown comes back.
  await page.click('#pick')
  const stat = await page.locator('.stat-b').boundingBox()
  await page.mouse.move(stat.x + 3, stat.y + 3)
  await page.waitForTimeout(50)
  const hoverLabel = () => page.evaluate(() => document.querySelector('.io-recorder-hover-label').textContent)
  const onStat = await hoverLabel()
  await page.keyboard.press('ArrowUp')
  await page.keyboard.press('ArrowUp')
  const onWidget = await hoverLabel()
  await page.keyboard.press('ArrowDown')
  const onParent = await hoverLabel()
  await page.mouse.move(stat.x + 4, stat.y + 3)
  const afterJitter = await hoverLabel()
  console.log('climb', JSON.stringify({ onStat, onWidget, onParent, afterJitter }))
  if (onWidget !== '[wire\\:name="App\\\\Filament\\\\Widgets\\\\StatsOverview"]') failures.push(`climb: expected the widget root, got ${onWidget}`)
  if (onParent === onWidget || onParent === onStat) failures.push(`climb: ArrowDown should select the middle element, got ${onParent}`)
  if (afterJitter !== onParent) failures.push('climb: a small mouse move reset the selection')
  // Moving onto another child of the climbed ancestor (on the way to the click) keeps it.
  await page.keyboard.press('ArrowUp')
  const sibling = await page.locator('.stat:not(.stat-b)').boundingBox()
  await page.mouse.move(sibling.x + 3, sibling.y + 3)
  const afterSibling = await hoverLabel()
  console.log('climb sibling', JSON.stringify({ afterSibling }))
  if (afterSibling !== onWidget) failures.push(`climb: moving inside the climbed ancestor reset the selection to ${afterSibling}`)
  const nav = await page.locator('.nav-posts').boundingBox()
  await page.mouse.move(nav.x + 3, nav.y + 3)
  const outside = await hoverLabel()
  if (outside === onWidget) failures.push('climb: leaving the climbed ancestor kept it selected')
  await page.keyboard.press('Escape')

  // UI flow: pick -> hover -> click -> fill -> add
  await page.click('#pick')
  const btn = await page.locator('#btn-tour').boundingBox()
  await page.mouse.move(btn.x + 5, btn.y + 5)
  await page.waitForTimeout(100)
  const hover = await page.evaluate(() => ({ visible: getComputedStyle(document.querySelector('.io-recorder-hover')).display !== 'none', label: document.querySelector('.io-recorder-hover-label').textContent, cls: document.querySelector('.io-recorder-hover').className }))
  console.log('hover', JSON.stringify(hover))
  await page.mouse.click(btn.x + 5, btn.y + 5)
  await page.waitForSelector('#io-step-title')
  const draft = await page.evaluate(() => ({ selector: document.querySelector('#draft-selector').textContent, score: document.querySelector('#draft-score').textContent, picking: document.body.classList.contains('io-recorder-picking') }))
  console.log('draft', JSON.stringify(draft))
  await page.fill('#io-step-title', 'Export step')
  await page.fill('#io-step-body', 'First line\n\nSecond paragraph')
  await page.click('#add')
  await page.waitForSelector('#steps li')
  // Unsaved steps must survive an accidental navigation, and the panel must sit above dev toolbars (Debugbar: 100000000).
  const guard = await page.evaluate(() => {
    const event = new Event('beforeunload', { cancelable: true })
    window.dispatchEvent(event)
    return { blocked: event.defaultPrevented, panelZ: Number(getComputedStyle(document.querySelector('.io-recorder-panel')).zIndex) }
  })
  console.log('guard', JSON.stringify(guard))
  if (!guard.blocked) failures.push('unload: leaving with unsaved steps was not guarded')
  if (!(guard.panelZ > 100000000)) failures.push(`panel: z-index ${guard.panelZ} sits below Laravel Debugbar`)
  // Reopening a saved step shows the typed text, not the stored <p> markup.
  const reopened = await page.evaluate(() => {
    const recorder = Alpine.$data(document.querySelector('[x-data^="infinitoOnboardingRecorder"]'))
    recorder.editStep(0)
    const body = recorder.draft.body
    recorder.cancelEdit()
    return body
  })
  console.log('reopened', JSON.stringify(reopened))
  if (reopened !== 'First line\n\nSecond paragraph') failures.push(`edit: expected the typed text, got ${JSON.stringify(reopened)}`)
  // second step: deep element (red)
  await page.click('#pick')
  const deep = await page.locator('.deep >> nth=1').boundingBox()
  await page.mouse.move(deep.x + 2, deep.y + 2)
  await page.waitForTimeout(50)
  await page.mouse.click(deep.x + 2, deep.y + 2)
  await page.waitForSelector('#io-step-title')
  const hint = await page.evaluate(() => document.querySelector('#draft-hint').textContent)
  console.log('hint', hint)
  await page.fill('#io-step-title', 'Deep step')
  await page.click('#add')
  const steps = await page.evaluate(() => Array.from(document.querySelectorAll('#steps li')).map((li) => [li.dataset.score, li.textContent]))
  console.log('steps', JSON.stringify(steps))
  // preview
  await page.click('#preview')
  await page.waitForSelector('.driver-popover.io-popover', { timeout: 8000 })
  const preview = await page.evaluate(() => ({ title: document.querySelector('.driver-popover-title')?.textContent, body: document.querySelector('.driver-popover-description')?.innerHTML, panelHidden: getComputedStyle(document.querySelector('.io-recorder-panel')).display === 'none' }))
  console.log('preview', JSON.stringify(preview))
  await page.keyboard.press('Escape')
  await page.waitForTimeout(300)
  const after = await page.evaluate(() => ({ overlay: !!document.querySelector('.driver-overlay'), panelVisible: getComputedStyle(document.querySelector('.io-recorder-panel')).display !== 'none' }))
  console.log('after', JSON.stringify(after))
  console.log('errors', JSON.stringify(errors))
  await browser.close()
  if (failures.length || errors.length) {
    console.error('FAILED\n' + [...failures, ...errors].join('\n'))
    process.exit(1)
  }
})().catch((e) => { console.error('FAILED', e.message); process.exit(1) })
