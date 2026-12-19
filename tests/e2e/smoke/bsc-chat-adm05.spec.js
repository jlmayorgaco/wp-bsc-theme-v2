const { test, expect } = require('@playwright/test');
const { spawnSync } = require('node:child_process');
const path = require('node:path');
const plugin = path.resolve(__dirname, '../../../plugins/bsc-chat');
const php = process.env.BSC_PHP || process.env.PHP_BINARY || 'php';

function render(persist) {
	const stub = `
	define('ABSPATH', __DIR__);
	function esc_attr($v) { return htmlspecialchars($v, ENT_QUOTES, 'UTF-8'); }
	function esc_url($v) { return htmlspecialchars($v, ENT_QUOTES, 'UTF-8'); }
	$rest_url = 'https://example.invalid/wp-json/bsc-chat/v1';
	$back_url = '/wp-admin/'; $inbox_url = '/wp-admin/admin.php?page=bsc-chat-inbox'; $nonce = 'fixture-nonce'; $mode = 'supervised';
	if ($argv[2] === '1') { $personality_store = true; }
	require $argv[1] . '/views/assistant.php';
	`;
	const result = spawnSync(php, ['-r', stub, plugin, persist ? '1' : '0'], { encoding: 'utf8' });
	if (result.status !== 0) throw new Error(result.stderr || String(result.error));
	return result.stdout;
}

const base = () => ({
	version: 1, status: 'active', instructions: 'Pregunta por preferencias.',
	greeting: '¡Hola! Soy BSC.', handoff: 'Te atenderá una asesora.', mode: 'suggest',
	topics: ['catalog', 'bundles', 'policies'], channels: ['whatsapp', 'instagram'],
	daily_limit_cents: 0, created_at: '2026-01-01T00:00:00Z'
});

async function mount(page, state = {}, options = {}) {
	await page.setViewportSize({ width: options.width || 1366, height: 900 });
	await page.clock.setFixedTime(new Date('2026-12-18T15:00:00-05:00'));
	state.versions = [base()];
	state.calls = [];
	await page.route('https://example.invalid/**', async route => {
		const req = route.request();
		const url = new URL(req.url());
		if (url.pathname === '/wp-admin/') return route.fulfill({ contentType: 'text/html', body: '<main></main>' });
		const endpoint = url.pathname.split('/bsc-chat/v1/')[1];
		const body = req.postDataJSON();
		state.calls.push({ endpoint, body, key: req.headers()['idempotency-key'] });
		if (state.fail) {
			const status = state.fail;
			state.fail = 0;
			return route.fulfill({ status, json: {} });
		}
		let result;
		if (endpoint === 'settings') result = { items: state.versions.slice().reverse() };
		else if (endpoint === 'settings/drafts') {
			result = { ...body, version: state.versions.length + 1, status: 'draft', created_at: '2026-01-01T00:00:00Z' };
			state.versions.push(result);
		} else if (endpoint.endsWith('/publish')) {
			const version = Number(endpoint.split('/')[1]);
			state.versions.forEach(v => { if (v.status === 'active') v.status = 'archived'; });
			result = state.versions.find(v => v.version === version);
			result.status = 'active';
		} else return route.fulfill({ status: 404, json: {} });
		return route.fulfill({ json: result });
	});
	await page.goto('https://example.invalid/wp-admin/');
	await page.setContent('<meta name="viewport" content="width=device-width, initial-scale=1">' + render(options.persist !== false));
	await page.addStyleTag({ path: path.join(plugin, 'assets/css/tokens.css') });
	await page.addStyleTag({ path: path.join(plugin, 'assets/css/assistant.css') });
	for (const file of ['api.js', 'assistant.js']) await page.addScriptTag({ path: path.join(plugin, 'assets/js', file) });
	await expect(page.getByRole('status')).toContainText('Activa v1');
	await page.getByRole('button', { name: 'Personalidad' }).click();
}

const channels = ['WhatsApp', 'Instagram', 'Chat web'];
const bubble = (page, name) => page.getByRole('article', { name: 'Vista previa en ' + name });
const emojis = text => (text.match(/\p{Extended_Pictographic}/gu) || []).length;

async function setDay(page, day, open, from, to) {
	const box = page.getByRole('checkbox', { name: day, exact: true });
	if ((await box.isChecked()) !== open) await box.setChecked(open);
	if (open) {
		await page.getByLabel(day + ' abre').fill(from);
		await page.getByLabel(day + ' cierra').fill(to);
	}
}

test('cambiar el saludo se ve en los tres canales y no toca lo publicado', async ({ page }) => {
	const state = {};
	await mount(page, state);
	await page.getByLabel('Saludo', { exact: true }).fill('Buenas tardes, bienvenida a BSC');
	await page.getByLabel('Emojis').selectOption('none');
	for (const name of channels) await expect(bubble(page, name)).toContainText('Buenas tardes, bienvenida a BSC');
	await expect(page.getByRole('status')).toContainText('sin guardar');
	expect(state.versions[0].greeting).toBe('¡Hola! Soy BSC.');
	expect(state.calls.filter(c => c.body)).toHaveLength(0);
	await page.getByRole('button', { name: 'Guardar borrador' }).click();
	await expect(page.getByRole('status')).toContainText('Borrador v2');
	expect(state.versions.find(v => v.status === 'active').greeting).toBe('¡Hola! Soy BSC.');
	expect(state.calls.some(c => c.endpoint.endsWith('/publish'))).toBe(false);
});

test('los emojis ninguno, moderado y frecuente se reflejan en la vista previa', async ({ page }) => {
	await mount(page);
	await page.getByLabel('Saludo', { exact: true }).fill('Hola 😀 bienvenida');
	await page.getByLabel('Emojis').selectOption('none');
	for (const name of channels) expect(emojis(await bubble(page, name).innerText())).toBe(0);
	await page.getByLabel('Emojis').selectOption('moderate');
	for (const name of channels) expect(emojis(await bubble(page, name).innerText())).toBe(1);
	await page.getByLabel('Emojis').selectOption('frequent');
	for (const name of channels) expect(emojis(await bubble(page, name).innerText())).toBeGreaterThanOrEqual(3);
});

test('la vista previa muestra el mensaje fuera de horario y el tono', async ({ page }) => {
	await mount(page);
	await page.getByLabel('Emojis').selectOption('none');
	await page.getByLabel('Mensaje fuera de horario').fill('Volvemos mañana a las 9.');
	await page.getByLabel('Mensaje a mostrar').selectOption('after_hours');
	for (const name of channels) await expect(bubble(page, name)).toContainText('Volvemos mañana a las 9.');
	await page.getByLabel('Tono').selectOption('formal');
	await expect(page.getByRole('region', { name: 'Vista previa por canal' })).toContainText('Tono: Formal');
});

test('horario inválido o solapado se rechaza con mensaje claro y no guarda', async ({ page }) => {
	const state = {};
	await mount(page, state);
	await setDay(page, 'Lunes', true, '09:00', '09:00');
	await expect(page.getByRole('alert')).toContainText('Lunes: la apertura y el cierre no pueden ser la misma hora');
	await expect(page.getByRole('button', { name: 'Guardar borrador' })).toBeDisabled();
	await setDay(page, 'Lunes', true, '22:00', '02:00');
	await setDay(page, 'Martes', true, '01:00', '09:00');
	await expect(page.getByRole('alert')).toContainText('El horario del lunes se solapa con el del martes');
	await expect(page.getByRole('button', { name: 'Guardar borrador' })).toBeDisabled();
	await setDay(page, 'Martes', true, '02:00', '09:00');
	await expect(page.getByRole('alert')).toHaveCount(0);
	await expect(page.getByRole('button', { name: 'Guardar borrador' })).toBeEnabled();
	await page.getByLabel('Lunes abre').fill('');
	await expect(page.getByRole('alert')).toContainText('Lunes: indica la hora de apertura y de cierre');
	expect(state.calls.filter(c => c.body)).toHaveLength(0);
});

test('horario con medianoche y fines de semana', async ({ page }) => {
	await mount(page);
	await setDay(page, 'Viernes', true, '22:00', '02:00');
	await expect(page.locator('[data-day="fri"] small')).toBeVisible();
	await expect(page.locator('[data-day="mon"] small')).toBeHidden();
	await setDay(page, 'Sábado', false);
	await setDay(page, 'Domingo', false);
	const check = async (day, time) => {
		await page.getByLabel('Comprobar día').selectOption(day);
		await page.getByLabel('Comprobar hora').fill(time);
		return page.getByTestId('hours-result').innerText();
	};
	expect(await check('fri', '23:30')).toContain('Abierto');
	expect(await check('sat', '01:59')).toContain('Abierto');
	expect(await check('sat', '02:00')).toContain('Cerrado');
	expect(await check('sat', '12:00')).toContain('Cerrado');
	expect(await check('sun', '12:00')).toContain('Cerrado');
	expect(await check('mon', '12:00')).toContain('Abierto');
	expect(await check('fri', '21:59')).toContain('Cerrado');
	// Domingo cerrado y lunes 09:00 abre: el cierre del viernes no se arrastra al lunes.
	expect(await check('mon', '08:59')).toContain('Cerrado');
	// El reloj fijo es viernes 15:00 en Bogotá: queda fuera del tramo 22:00–02:00.
	await expect(page.getByTestId('hours-now')).toContainText('Cerrado');
	await setDay(page, 'Viernes', true, '09:00', '18:00');
	await expect(page.getByTestId('hours-now')).toContainText('Abierto');
});

test('el borrador con personalidad se envía y se conserva tras un error', async ({ page }) => {
	const state = {};
	await mount(page, state);
	await page.getByLabel('Tono').selectOption('fun');
	await page.getByLabel('Saludo', { exact: true }).fill('Hola, ¿qué buscas hoy?');
	state.fail = 503;
	await page.getByRole('button', { name: 'Guardar borrador' }).click();
	await expect(page.getByRole('status')).toContainText('No se pudo completar');
	await expect(page.getByLabel('Saludo', { exact: true })).toHaveValue('Hola, ¿qué buscas hoy?');
	await expect(page.getByLabel('Tono')).toHaveValue('fun');
	await page.getByRole('button', { name: 'Reintentar' }).click();
	await expect(page.getByRole('status')).toContainText('Borrador v2');
	const writes = state.calls.filter(c => c.endpoint === 'settings/drafts');
	expect(writes[0].key).toBe(writes[1].key);
	expect(writes[1].body.personality.tone).toBe('fun');
	expect(writes[1].body.personality.hours.timezone).toBe('America/Bogota');
	expect(writes[1].body.personality.hours.weekly.mon).toEqual([['09:00', '18:00']]);
	expect(writes[1].body.personality.hours.weekly.sun).toEqual([]);
});

test('sin soporte del almacén no se envía personality y se avisa', async ({ page }) => {
	const state = {};
	await mount(page, state, { persist: false });
	await expect(page.getByText('todavía no se guardan en el servidor')).toBeVisible();
	await page.getByLabel('Saludo', { exact: true }).fill('Otro saludo');
	await page.getByRole('button', { name: 'Guardar borrador' }).click();
	await expect(page.getByRole('status')).toContainText('Borrador v2');
	const write = state.calls.find(c => c.endpoint === 'settings/drafts');
	expect(Object.keys(write.body)).not.toContain('personality');
});

test('conflicto de versión conserva el texto y compara la personalidad', async ({ page }) => {
	const state = {};
	await mount(page, state);
	await page.getByLabel('Saludo', { exact: true }).fill('Saludo local');
	await page.getByLabel('Emojis').selectOption('frequent');
	await page.getByRole('button', { name: 'Guardar borrador' }).click();
	await expect(page.getByRole('status')).toContainText('Borrador v2');
	state.fail = 409;
	await page.getByRole('button', { name: 'Publicar borrador' }).click();
	await expect(page.getByRole('status')).toContainText('Conflicto');
	await page.getByRole('button', { name: 'Actualizar y comparar' }).click();
	await expect(page.getByText('Comparación con la versión activa')).toBeVisible();
	await expect(page.locator('[data-diff]')).toContainText('Emojis');
	await page.getByRole('button', { name: 'Personalidad' }).click();
	await expect(page.getByLabel('Saludo', { exact: true })).toHaveValue('Saludo local');
	await expect(page.getByLabel('Emojis')).toHaveValue('frequent');
});

test('teclado, foco y nombres accesibles', async ({ page }) => {
	await mount(page);
	const panel = page.locator('[data-panel="personality"]');
	for (const name of ['Tono', 'Saludo', 'Emojis', 'Mensaje fuera de horario', 'Mensaje a mostrar', 'Comprobar día', 'Comprobar hora', 'Lunes abre', 'Lunes cierra']) {
		await expect(page.getByLabel(name, { exact: true })).toBeVisible();
	}
	for (const name of ['Lunes', 'Sábado', 'Domingo']) await expect(page.getByRole('checkbox', { name, exact: true })).toBeVisible();
	await expect(page.getByRole('region', { name: 'Vista previa por canal' })).toBeVisible();
	const unnamed = await panel.locator('input, select, textarea, button').evaluateAll(nodes => nodes.filter(n => !n.labels?.length && !n.getAttribute('aria-label')).length);
	expect(unnamed).toBe(0);
	await page.getByLabel('Tono').focus();
	const order = [];
	for (let i = 0; i < 5; i += 1) {
		await page.keyboard.press('Tab');
		order.push(await page.evaluate(() => document.activeElement.getAttribute('aria-label') || document.activeElement.labels?.[0]?.textContent.trim().split('\n')[0] || ''));
	}
	expect(order[0]).toContain('Saludo');
	expect(order[1]).toContain('Emojis');
	await page.getByLabel('Emojis').focus();
	await page.keyboard.press('ArrowDown');
	await expect(page.getByLabel('Emojis')).toHaveValue('frequent');
	const ring = await page.getByLabel('Saludo', { exact: true }).evaluate(n => { n.focus(); return getComputedStyle(n).outlineStyle; });
	expect(ring).not.toBe('none');
	const box = await page.getByRole('checkbox', { name: 'Lunes', exact: true }).boundingBox();
	expect(box.height).toBeGreaterThanOrEqual(24);
	await page.getByRole('checkbox', { name: 'Lunes', exact: true }).focus();
	await page.keyboard.press('Space');
	await expect(page.getByLabel('Lunes abre')).toBeHidden();
});

for (const width of [390, 1366]) {
	test('sin desbordamiento horizontal a ' + width + ' px', async ({ page }, info) => {
		await mount(page, {}, { width });
		const over = await page.evaluate(() => document.documentElement.scrollWidth - document.documentElement.clientWidth);
		expect(over).toBeLessThanOrEqual(0);
		for (const name of channels) await expect(bubble(page, name)).toBeVisible();
		const box = await bubble(page, 'Chat web').boundingBox();
		expect(box.x + box.width).toBeLessThanOrEqual(width + 1);
		const shot = await page.screenshot({ fullPage: true });
		await info.attach('adm05-' + width, { body: shot, contentType: 'image/png' });
		// Con BSC_ADM05_SHOTS=<carpeta> deja las capturas de evidencia (datos sintéticos).
		if (process.env.BSC_ADM05_SHOTS && info.project.name === 'desktop') require('node:fs').writeFileSync(path.join(process.env.BSC_ADM05_SHOTS, 'ADM05-' + width + '.png'), shot);
	});
}

test('permiso retirado oculta la personalidad', async ({ page }) => {
	const state = {};
	await mount(page, state);
	await page.getByLabel('Saludo', { exact: true }).fill('Otro');
	state.fail = 403;
	await page.getByRole('button', { name: 'Guardar borrador' }).click();
	await expect(page.getByRole('status')).toContainText('permiso');
	await expect(page.getByLabel('Saludo', { exact: true })).toBeHidden();
});

test('BusinessHours en PHP: America/Bogota, medianoche, fines de semana, solapes e inválidos', async () => {
	const script = `
	require $argv[1] . '/src/Application/Assistant/BusinessHours.php';
	use BSC\\Chat\\Application\\Assistant\\BusinessHours;
	$out = [];
	$at = static fn ( string $iso ) => new DateTimeImmutable( $iso );
	$week = [ 'mon' => [ [ '09:00', '18:00' ] ], 'tue' => [ [ '09:00', '18:00' ] ], 'wed' => [ [ '09:00', '18:00' ] ], 'thu' => [ [ '09:00', '18:00' ] ], 'fri' => [ [ '22:00', '02:00' ] ], 'sat' => [], 'sun' => [] ];
	$h = BusinessHours::from_array( [ 'timezone' => 'America/Bogota', 'weekly' => $week ] );
	// 2026-12-18 es viernes; Bogotá es UTC-5 todo el año.
	$out['fri_2330_bogota'] = $h->is_open( $at( '2026-12-18T23:30:00-05:00' ) );
	$out['fri_2330_bogota_as_utc'] = $h->is_open( $at( '2026-12-19T04:30:00+00:00' ) );
	$out['sat_0159'] = $h->is_open( $at( '2026-12-19T01:59:00-05:00' ) );
	$out['sat_0200'] = $h->is_open( $at( '2026-12-19T02:00:00-05:00' ) );
	$out['sat_noon'] = $h->is_open( $at( '2026-12-19T12:00:00-05:00' ) );
	$out['sun_noon'] = $h->is_open( $at( '2026-12-20T12:00:00-05:00' ) );
	$out['mon_0859'] = $h->is_open( $at( '2026-12-21T08:59:00-05:00' ) );
	$out['mon_0900'] = $h->is_open( $at( '2026-12-21T09:00:00-05:00' ) );
	$out['mon_1800'] = $h->is_open( $at( '2026-12-21T18:00:00-05:00' ) );
	// Domingo a lunes: el cierre del domingo 23:00-01:00 llega al lunes y la semana da la vuelta.
	$wrap = BusinessHours::from_array( [ 'weekly' => [ 'sun' => [ [ '23:00', '01:00' ] ] ] ] );
	$out['wrap_mon_0030'] = $wrap->is_open( $at( '2026-12-21T00:30:00-05:00' ) );
	$out['wrap_mon_0100'] = $wrap->is_open( $at( '2026-12-21T01:00:00-05:00' ) );
	$out['default_zone'] = $wrap->to_array()['timezone'];
	$err = static function ( array $data ) { try { BusinessHours::from_array( $data ); return 'ok'; } catch ( InvalidArgumentException $e ) { return $e->getMessage(); } };
	$out['same'] = $err( [ 'weekly' => [ 'mon' => [ [ '09:00', '09:00' ] ] ] ] );
	$out['overlap_midnight'] = $err( [ 'weekly' => [ 'mon' => [ [ '22:00', '02:00' ] ], 'tue' => [ [ '01:00', '09:00' ] ] ] ] );
	$out['overlap_same_day'] = $err( [ 'weekly' => [ 'mon' => [ [ '09:00', '12:00' ], [ '11:00', '14:00' ] ] ] ] );
	$out['overlap_week_wrap'] = $err( [ 'weekly' => [ 'sun' => [ [ '22:00', '03:00' ] ], 'mon' => [ [ '02:00', '05:00' ] ] ] ] );
	$out['touching_ok'] = $err( [ 'weekly' => [ 'mon' => [ [ '09:00', '12:00' ], [ '12:00', '14:00' ] ] ] ] );
	$out['bad_time'] = $err( [ 'weekly' => [ 'mon' => [ [ '9:00', '18:00' ] ] ] ] );
	$out['bad_hour'] = $err( [ 'weekly' => [ 'mon' => [ [ '25:00', '18:00' ] ] ] ] );
	$out['bad_day'] = $err( [ 'weekly' => [ 'lun' => [ [ '09:00', '18:00' ] ] ] ] );
	$out['bad_zone'] = $err( [ 'timezone' => 'America/New_York', 'weekly' => [] ] );
	$out['bad_shape'] = $err( [ 'weekly' => [ 'mon' => 'abierto' ] ] );
	$out['too_many'] = $err( [ 'weekly' => [ 'mon' => [ [ '01:00', '02:00' ], [ '03:00', '04:00' ], [ '05:00', '06:00' ], [ '07:00', '08:00' ], [ '09:00', '10:00' ] ] ] ] );
	$out['end_2400'] = $err( [ 'weekly' => [ 'mon' => [ [ '09:00', '24:00' ] ] ] ] );
	echo json_encode( $out );
	`;
	const result = spawnSync(php, ['-r', script, plugin], { encoding: 'utf8' });
	expect(result.status, result.stderr).toBe(0);
	const out = JSON.parse(result.stdout);
	expect(out).toMatchObject({
		fri_2330_bogota: true, fri_2330_bogota_as_utc: true, sat_0159: true, sat_0200: false, sat_noon: false, sun_noon: false,
		mon_0859: false, mon_0900: true, mon_1800: false, wrap_mon_0030: true, wrap_mon_0100: false,
		default_zone: 'America/Bogota', touching_ok: 'ok', end_2400: 'ok'
	});
	expect(out.same).toBe('same_time');
	expect(out.overlap_midnight).toBe('overlap');
	expect(out.overlap_same_day).toBe('overlap');
	expect(out.overlap_week_wrap).toBe('overlap');
	expect(out.bad_time).toBe('time_invalid');
	expect(out.bad_hour).toBe('time_invalid');
	expect(out.bad_day).toBe('day_invalid');
	expect(out.bad_zone).toBe('timezone_invalid');
	expect(out.bad_shape).toBe('shape_invalid');
	expect(out.too_many).toBe('too_many');
});

// Ronda 2 ------------------------------------------------------------------

test('sin soporte del almacén, un cambio solo de personalidad no habilita Guardar ni crea borrador', async ({ page }) => {
	const state = {};
	await mount(page, state, { persist: false });
	await page.getByLabel('Tono').selectOption('formal');
	await page.getByRole('button', { name: 'Instrucciones', exact: true }).click();
	await expect(page.getByRole('button', { name: 'Guardar borrador' })).toBeDisabled();
	await expect(page.getByRole('status')).toContainText('personalidad');
	await expect(page.getByRole('status')).toContainText('sin guardar');
	expect(state.calls.filter(c => c.body)).toHaveLength(0);
});

test('sin soporte del almacén, guardar y publicar avisan desde cualquier pestaña', async ({ page }) => {
	const state = {};
	await mount(page, state, { persist: false });
	await page.getByLabel('Tono').selectOption('formal');
	await page.getByRole('button', { name: 'Instrucciones', exact: true }).click();
	await page.getByRole('textbox', { name: 'Instrucciones de venta' }).fill('Otra instrucción.');
	await page.getByRole('button', { name: 'Guardar borrador' }).click();
	await expect(page.getByRole('status')).toContainText('Borrador v2');
	await expect(page.getByRole('status')).toContainText('ajustes de personalidad no se guardaron');
	await page.getByRole('button', { name: 'Publicar borrador' }).click();
	await expect(page.getByRole('status')).toContainText('v2 publicada');
	await expect(page.getByRole('status')).toContainText('ajustes de personalidad no se guardaron');
});

test('con soporte del almacén, un cambio de personalidad sí habilita Guardar', async ({ page }) => {
	await mount(page);
	await page.getByLabel('Tono').selectOption('formal');
	await expect(page.getByRole('button', { name: 'Guardar borrador' })).toBeEnabled();
});

test('con Emojis ninguno se conservan ©, ® y ™', async ({ page }) => {
	await mount(page);
	await page.getByLabel('Saludo', { exact: true }).fill('BSC™ © ® 😀');
	await page.getByLabel('Emojis').selectOption('none');
	await expect(bubble(page, 'WhatsApp').locator('[data-bubble]')).toHaveText('BSC™ © ®');
});

test('con el saludo vacío la vista previa muestra un marcador y no el emoji suelto', async ({ page }) => {
	await mount(page);
	await page.getByLabel('Saludo', { exact: true }).fill('');
	await page.getByLabel('Emojis').selectOption('frequent');
	for (const name of channels) {
		const text = await bubble(page, name).innerText();
		expect(text).toContain('Escribe un mensaje para ver la vista previa');
		expect(emojis(text)).toBe(0);
	}
});

test('BusinessHours rechaza una hora con salto de línea final', async () => {
	const script = `
	require $argv[1] . '/src/Application/Assistant/BusinessHours.php';
	try { BSC\\Chat\\Application\\Assistant\\BusinessHours::from_array( [ 'weekly' => [ 'mon' => [ [ "09:00\\n", '18:00' ] ] ] ] ); echo 'ok'; }
	catch ( InvalidArgumentException $e ) { echo $e->getMessage(); }
	`;
	const result = spawnSync(php, ['-r', script, plugin], { encoding: 'utf8' });
	expect(result.stdout).toBe('time_invalid');
});
