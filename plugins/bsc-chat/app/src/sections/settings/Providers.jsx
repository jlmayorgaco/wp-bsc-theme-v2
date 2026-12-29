// Ajustes · Proveedores y claves (ADM20), migrado con paridad desde views/providers.php y assets/js/providers.js.
//
// Reglas de seguridad que se conservan literalmente (tres rondas de revisión en ADM20):
//  - El servidor nunca manda una clave guardada: solo si existe, de dónde viene, cómo termina y cuándo cambió.
//  - El campo de clave es `type=password` con `autocomplete="new-password"`, no recibe ningún valor guardado y no vive en el
//    estado de React: es un campo no controlado que se vacía al enviar, con éxito o con error, y al desmontarse la fila.
//  - Borrar y generar la clave de cifrado piden confirmación en línea con el mismo texto de ADM20.
//  - Una acción a la vez, cada una con su propia clave de idempotencia.
import { Fragment, createElement, useEffect, useRef, useState } from '@wordpress/element';
import { FatalState, Heading, Notice, fatalKind } from '../assistant/common.jsx';
import { whenYear } from './format.js';
import { ConnectionGuide } from './Channels.jsx';

const LABELS = {
  deepseek: 'DeepSeek',
  openai: 'OpenAI',
  anthropic: 'Anthropic',
  gemini: 'Gemini',
  transcriber: 'Transcripción de voz',
  meta_token: 'WhatsApp · token de acceso',
  meta_app: 'WhatsApp · secreto de la aplicación',
  meta_verify: 'WhatsApp · token de verificación',
  meta_ig_token: 'Instagram · token de acceso',
  meta_ig_app: 'Instagram · secreto de la aplicación',
  meta_ig_verify: 'Instagram · token de verificación',
};
// Para qué sirve cada clave, en lenguaje de la persona que administra. El nombre técnico queda como detalle secundario.
const PURPOSES = {
  deepseek: 'Permite que el asistente redacte respuestas con DeepSeek.',
  openai: 'Reservada para OpenAI. Aún no tiene conexión en el chat.',
  anthropic: 'Reservada para Anthropic. Aún no tiene conexión en el chat.',
  gemini: 'Reconoce productos en fotos de WhatsApp con permiso. Requiere visión activa y límites de gasto.',
  transcriber: 'Permite transcribir las notas de voz de las clientas.',
  meta_token: 'Permite que el chat envíe y descargue mensajes de WhatsApp.',
  meta_app: 'Permite comprobar que los avisos que llegan de Meta son auténticos.',
  meta_verify: 'Permite que Meta confirme la dirección que recibe los avisos.',
  meta_ig_token: 'Permite que el chat envíe y reciba mensajes de Instagram. Instagram usa sus tres claves propias, juntas: no reutiliza las de WhatsApp.',
  meta_ig_app: 'Permite comprobar que los avisos que llegan de Instagram son auténticos. Va con las otras dos claves de Instagram.',
  meta_ig_verify: 'Permite que Meta confirme la dirección que recibe los avisos de Instagram. Va con las otras dos claves de Instagram.',
};
const TECH = 'Nombre técnico en el servidor: ';
const SOURCES = {
  env: 'definida en el servidor (solo lectura)',
  constant: 'definida en el servidor (solo lectura)',
  file: 'archivo de entorno',
  none: 'sin definir',
};
const FILE_REASONS = {
  no_location: 'No se pudo determinar dónde guardar el archivo.',
  invalid_path: 'La ruta del archivo no es válida.',
  inside_web_root: 'La ruta configurada está dentro de la carpeta pública de WordPress, así que no se usa.',
  default_inside_web_root: 'La ubicación por omisión queda dentro de la carpeta pública del servidor. Define BSC_CHAT_ENV_FILE con una ruta fuera de ella.',
  directory_missing: 'La carpeta del archivo no existe.',
  unreadable: 'El archivo de claves no se puede leer; revísalo en el servidor.',
  not_writable: 'El servidor no puede escribir en el archivo o en su carpeta.',
};
const NO_ADAPTER = 'Guardada; este proveedor aún no tiene conexión en el chat';
const FORMAT = 'La clave no tiene un formato válido: de 8 a 512 caracteres, sin espacios, comillas ni barra invertida.';
const VALUE = /^[\x21\x23-\x26\x28-\x5b\x5d-\x5f\x61-\x7e]{8,512}$/;

const labelOf = (id) => LABELS[id] || id;
const valid = (data) => data && Array.isArray(data.providers) && data.encryption && data.file
  && data.providers.every((p) => p && typeof p.id === 'string' && typeof p.name === 'string' && typeof p.configured === 'boolean');

function describe(p) {
  if (!p.configured) return 'Sin configurar';
  const parts = ['Configurada'];
  if (p.last4) parts.push('termina en ••••' + p.last4);
  parts.push('origen: ' + (SOURCES[p.source] || 'desconocido'));
  if (p.updated_at) parts.push('actualizada el ' + whenYear(p.updated_at));
  return parts.join(' · ');
}

/** UX07: el nombre técnico y la ruta son para quien da soporte; el mensaje útil queda arriba, sin jerga. */
function Support({ children }) {
  return (
    <details className="bsc-set__support" data-support>
      <summary>Detalles para soporte</summary>
      {children}
    </details>
  );
}

/** Línea que se agrega a mano cuando el servidor no puede escribir el archivo. Nunca lleva el valor. */
function ManualLine({ name, file }) {
  return (
    <>
      <p className="bsc-set__note" data-manual-lead>Esta clave no se puede guardar desde aquí. Pide a quien administra el servidor que la agregue; en «Detalles para soporte» está lo que necesita.</p>
      <Support>
        <p className="bsc-set__manual">
          {'Agrega esta línea al archivo del servidor' + (file.path ? ' (' : '.')}
          {file.path ? <><code>{file.path}</code>{').'}</> : null}
          {' '}
          <code>{name + '='}</code>
          {' seguida de la clave.'}
        </p>
      </Support>
    </>
  );
}

/** Confirmación en línea: reemplaza la fila de botones, Escape cancela y el foco cae en «Cancelar». */
function Confirm({ message, yes, onYes, onCancel, busy }) {
  const cancel = useRef(null);
  useEffect(() => { if (cancel.current) cancel.current.focus(); }, []);
  return (
    <div className="bsc-set__confirm" role="group" aria-label="Confirmar" data-confirm onKeyDown={(event) => { if (event.key === 'Escape') onCancel(); }}>
      <p>{message}</p>
      <div className="bsc-set__actions">
        <button type="button" className="bsc-app__button bsc-app__button--solid" data-confirm-yes disabled={busy} onClick={onYes}>{yes}</button>
        <button type="button" className="bsc-app__button" data-confirm-no ref={cancel} onClick={onCancel}>Cancelar</button>
      </div>
    </div>
  );
}

function ProviderRow({ p, file, busy, onSave, onDelete }) {
  const label = labelOf(p.id);
  const input = useRef(null);
  const trigger = useRef(null);
  const [asking, setAsking] = useState(false);
  const id = 'bsc-providers-' + p.id;
  const server = p.source === 'env' || p.source === 'constant';
  return (
    <li className="bsc-set__provider" data-provider={p.id} data-state={p.configured ? 'configured' : 'missing'} data-source={p.source}>
      <h3>{label}</h3>
      {PURPOSES[p.id] ? <p className="bsc-set__note" data-purpose>{PURPOSES[p.id]}</p> : null}
      <p className="bsc-set__state" data-state-text="">{describe(p)}</p>
      <Support><p className="bsc-set__note bsc-set__tech" data-tech>{TECH}<code className="bsc-set__name">{p.name}</code></p></Support>
      {!p.connected ? <p className="bsc-set__note">{p.configured ? NO_ADAPTER + '.' : 'Este proveedor aún no tiene conexión en el chat: puedes dejar la clave lista.'}</p> : null}
      {server ? <p className="bsc-set__note">Esta clave la define el servidor. Para cambiarla hay que editar el entorno del servidor o wp-config.php.</p> : null}
      {server ? <p className="bsc-set__note" data-server-next>Para cambiarla, pide el cambio a quien administra el servidor.</p> : null}
      {!server && !p.writable ? <ManualLine name={p.name} file={file} /> : null}
      {!server && p.writable ? (
        <form
          className="bsc-set__form"
          noValidate
          onSubmit={(event) => {
            event.preventDefault();
            onSave(p, input.current);
          }}
        >
          <label htmlFor={id}>{(p.configured ? 'Reemplazar la clave de ' : 'Clave de ') + label}</label>
          <input
            ref={input}
            type="password"
            id={id}
            autoComplete="new-password"
            autoCapitalize="off"
            spellCheck={false}
            maxLength={512}
            data-input=""
            aria-describedby={id + '-help'}
          />
          <small className="bsc-set__help" id={id + '-help'}>De 8 a 512 caracteres, sin espacios, comillas ni barra invertida.</small>
          <div className="bsc-set__actions" hidden={asking}>
            <button type="submit" className="bsc-app__button bsc-app__button--solid" data-save="" disabled={busy}>{p.configured ? 'Reemplazar' : 'Guardar'}</button>
            {p.source === 'file' ? <button type="button" className="bsc-app__button" data-delete="" ref={trigger} disabled={busy} onClick={() => setAsking(true)}>Borrar</button> : null}
          </div>
          {asking ? (
            <Confirm
              message={'¿Borrar la clave de ' + label + ' del archivo del servidor? El proveedor queda sin clave.'}
              yes="Sí, borrar"
              busy={busy}
              onYes={() => { setAsking(false); onDelete(p); }}
              onCancel={() => { setAsking(false); window.setTimeout(() => { if (trigger.current) trigger.current.focus(); }, 0); }}
            />
          ) : null}
        </form>
      ) : null}
    </li>
  );
}

function Encryption({ e, file, busy, onGenerate }) {
  const [asking, setAsking] = useState(false);
  const trigger = useRef(null);
  return (
    <div data-encryption-body>
      <p className="bsc-set__note" data-purpose>Protege los mensajes y los datos de las clientas que guarda el chat.</p>
      <Support><p className="bsc-set__note bsc-set__tech" data-tech>{TECH}<code className="bsc-set__name">{e.name}</code></p></Support>
      <p className="bsc-set__state" data-encryption-state="">
        {e.configured
          ? 'Configurada · origen: ' + (SOURCES[e.source] || 'desconocido') + (e.updated_at ? ' · actualizada el ' + whenYear(e.updated_at) : '') + (e.usable ? '' : ' · con forma incorrecta')
          : 'Sin configurar'}
      </p>
      <p className="bsc-set__note">Esta clave cifra los datos del módulo y no se edita aquí: cambiarla deja ilegibles los datos que ya están cifrados.</p>
      {e.mismatch ? <p className="bsc-set__note bsc-set__note--alert">La clave de cifrado no coincide con la de esta instalación. El módulo no arranca con ella: restaura la original desde tu copia segura.</p> : null}
      {e.lost ? <p className="bsc-set__note bsc-set__note--alert">Faltan las claves de cifrado de esta instalación. Restaura BSC_CHAT_ENCRYPTION_KEY desde tu copia segura; generar otra dejaría ilegibles los datos.</p> : null}
      {e.configured && !e.usable ? <p className="bsc-set__note">La clave presente no tiene la forma que el módulo exige (base64 de al menos 32 bytes). Corrígela en el servidor: desde aquí no se reemplaza.</p> : null}
      {!e.configured && !e.can_generate && !e.lost ? <ManualLine name={e.name} file={file} /> : null}
      {!e.configured && e.can_generate ? (
        <>
          <div className="bsc-set__actions" hidden={asking}>
            <button type="button" className="bsc-app__button" data-generate="" ref={trigger} disabled={busy} onClick={() => setAsking(true)}>Generar clave</button>
          </div>
          {asking ? (
            <Confirm
              message="Se generará una clave aleatoria de 32 bytes y se guardará en el archivo del servidor. Solo se puede hacer una vez y no se muestra. ¿Generarla?"
              yes="Sí, generar"
              busy={busy}
              onYes={() => { setAsking(false); onGenerate(); }}
              onCancel={() => { setAsking(false); window.setTimeout(() => { if (trigger.current) trigger.current.focus(); }, 0); }}
            />
          ) : null}
        </>
      ) : null}
    </div>
  );
}

export function Providers({ config, client }) {
  const [data, setData] = useState(null);
  const [status, setStatus] = useState('');
  const [firstFailed, setFirstFailed] = useState(false);
  const [notice, setNotice] = useState('');
  // Verdadero cuando un guardado o borrado falló: el servidor no cambia el archivo si algo falla, así que la clave anterior sigue vigente.
  const [kept, setKept] = useState(false);
  // UX07: qué hacer después de una falla. Es texto fijo: nunca se muestra el cuerpo de la respuesta del servidor (puede ser HTML).
  const [hint, setHint] = useState('');
  const [fatal, setFatal] = useState(null);
  const [busy, setBusy] = useState(false);
  const [focus, setFocus] = useState('');
  const busyRef = useRef(false);
  const fatalRef = useRef(null);
  const loaded = useRef(false);
  const alive = useRef(true);
  const root = useRef(null);
  const allowed = config.canManageKeys !== false;
  const [connection, setConnection] = useState(null);
  async function refreshConnection() {
    if (!allowed) return;
    try {
      const data = await client.get('channel-setup');
      setConnection(data.deepseek || null);
    } catch { setConnection(null); }
  }
  useEffect(() => { refreshConnection(); }, [allowed, client]);

  useEffect(() => {
    if (!focus || !root.current) return;
    const target = root.current.querySelector('[data-provider="' + focus + '"] [data-input]');
    if (target) target.focus();
    setFocus('');
  }, [focus, data]);

  function lock(error) {
    const kind = fatalKind(error);
    if (!kind) return false;
    fatalRef.current = kind;
    setFatal(kind);
    setData(null);
    setNotice('');
    setStatus('');
    return true;
  }

  async function load() {
    if (fatalRef.current || busyRef.current) return;
    busyRef.current = true;
    setBusy(true);
    setFirstFailed(false);
    if (loaded.current) setStatus('Actualizando…');
    try {
      const next = await client.get('providers');
      if (!alive.current) return;
      if (!valid(next)) throw new Error('Respuesta no válida.');
      loaded.current = true;
      setData(next);
      setStatus('Lista actualizada.');
    } catch (error) {
      if (!alive.current || lock(error)) return;
      if (loaded.current) {
        setStatus('');
        setNotice('No se pudo actualizar la lista. Lo que ves es la última lectura. Intenta de nuevo en un momento.');
      } else {
        setFirstFailed(true);
      }
    } finally {
      busyRef.current = false;
      if (alive.current) setBusy(false);
    }
  }
  useEffect(() => {
    alive.current = true;
    if (allowed) load();
    return () => { alive.current = false; };
  }, []);

  // Devuelve si conviene volver a leer el estado: el servidor ya cambió de opinión sobre la clave o el archivo.
  function failure(error) {
    setStatus('');
    if (error.status === 400) { setNotice(FORMAT); setHint('Copia la clave otra vez desde el panel del proveedor y pégala completa.'); }
    else if (error.status === 409) { setNotice('Esa clave ya la define el servidor, o ya existe, y no se puede cambiar desde aquí.'); setHint('La lista se actualiza sola. Si necesitas cambiarla, pide acceso a quien administra el servidor.'); }
    else if (error.status === 503) { setNotice('No se pudo escribir el archivo del servidor. Agrega la línea a mano o revisa los permisos de la carpeta.'); setHint('Puedes reintentar. Si sigue igual, pide a quien administra el servidor que revise los permisos.'); }
    else if (error.status === 429) { setNotice('No se pudo completar la acción. Revisa la conexión e inténtalo de nuevo.'); setHint('Hay demasiados intentos seguidos. Espera un momento antes de reintentar.'); }
    else { setNotice('No se pudo completar la acción. Revisa la conexión e inténtalo de nuevo.'); setHint('Revisa en la lista si la clave cambió antes de reintentar. Si se repite, pide ayuda a quien administra el sitio.'); }
    return error.status === 409 || error.status === 503;
  }

  // Una acción a la vez: cada envío usa su propia clave de idempotencia (la crea el cliente).
  async function act(request, ok, previous = false) {
    if (fatalRef.current || busyRef.current) return;
    busyRef.current = true;
    setBusy(true);
    setNotice('');
    setHint('');
    setKept(false);
    let reload = false;
    try {
      const next = await request();
      if (!valid(next)) throw new Error('Respuesta no válida.');
      setData(next);
      setConnection(null);
      await refreshConnection();
      ok(next);
    } catch (error) {
      if (!alive.current || lock(error)) return;
      reload = failure(error);
      setKept(previous && (error.status === 409 || error.status === 503));
    } finally {
      busyRef.current = false;
      if (alive.current) setBusy(false);
    }
    if (reload) await load();
  }

  async function saveKey(p, input) {
    const value = input.value;
    // El valor no sale de este campo: se vacía siempre, con éxito, con formato inválido o con error.
    if (!VALUE.test(value)) {
      input.value = '';
      setNotice(FORMAT);
      setHint('Copia la clave otra vez desde el panel del proveedor y pégala completa.');
      input.focus();
      return;
    }
    const label = labelOf(p.id);
    await act(() => client.put('providers/' + encodeURIComponent(p.id), { value }), (next) => {
      const row = next.providers.find((item) => item.id === p.id);
      setStatus('Clave de ' + label + ' guardada.' + (row && row.connected ? '' : ' ' + NO_ADAPTER + '.'));
      setFocus(p.id);
    }, true);
    input.value = '';
  }

  async function removeKey(p) {
    const label = labelOf(p.id);
    await act(() => client.del('providers/' + encodeURIComponent(p.id), { confirm: true }), () => {
      setStatus('Clave de ' + label + ' borrada.');
      setFocus(p.id);
    }, true);
  }

  async function generate() {
    await act(() => client.post('providers/encryption/generate', { confirm: true }), () => {
      setStatus('Clave de cifrado generada. No se muestra: queda guardada en el archivo del servidor.');
    });
  }

  if (fatal) {
    return (
      <div className="bsc-app__view bsc-set" data-view="settings-providers">
        <FatalState kind={fatal} heading="Proveedores" config={config} forbidden="Tu permiso para administrar las claves fue retirado." />
      </div>
    );
  }
  return (
    <div className="bsc-app__view bsc-set bsc-set--providers" data-view="settings-providers" ref={root} aria-busy={busy ? 'true' : undefined}>
      <header className="bsc-page__heading">
        <Heading>Proveedores</Heading>
        {allowed && data ? <button type="button" className="bsc-app__button" data-refresh disabled={busy} onClick={load}>Actualizar</button> : null}
      </header>
      {!allowed ? (
        <p className="bsc-app__status" role="status" data-denied>Solo quien administra el sitio (en multisitio, la red) puede ver o cambiar las claves de los proveedores.</p>
      ) : (
        <>
          <p className="bsc-set__hint">Guardar una clave no activa el proveedor. Las claves quedan en un archivo privado del servidor y solo verás su terminación.</p>
          <p className="bsc-app__status" role="status" aria-live="polite" data-status>{status}</p>
          {notice ? (
            <Notice data-notice actions={<button type="button" className="bsc-app__button" data-notice-close onClick={() => { setNotice(''); setHint(''); setKept(false); }}>Cerrar aviso</button>}>
              <p data-notice-text>{notice}</p>
              {hint ? <p data-notice-next>{hint}</p> : null}
              {kept ? <p data-notice-keep>La clave anterior sigue vigente: el cambio no se aplicó.</p> : null}
            </Notice>
          ) : null}
          {!data ? (
            <div className="bsc-set__load" data-load role="status" aria-live="polite">
              <span data-load-text>{firstFailed ? 'No se pudo leer el estado de los proveedores.' : 'Cargando los proveedores…'}</span>
              {firstFailed ? <span data-load-next>{' Pulsa «Reintentar». Si sigue igual, pide acceso o ayuda a quien administra el sitio.'}</span> : null}
              {firstFailed ? <button type="button" className="bsc-app__button" data-load-retry onClick={load}>Reintentar</button> : null}
            </div>
          ) : (
            <div data-main>
              {connection ? <ConnectionGuide connection={connection} client={client} onRefresh={refreshConnection} /> : null}
              <ul className="bsc-set__providers" data-providers aria-label="Proveedores">
                {data.providers.map((p) => <ProviderRow p={p} file={data.file} busy={busy} onSave={saveKey} onDelete={removeKey} key={p.id} />)}
              </ul>
              <details className="bsc-page__details" open={!data.file.writable}>
                <summary>Almacenamiento de claves</summary>
                <section className="bsc-set__card" data-file aria-labelledby="bsc-providers-file-title">
                  <h2 id="bsc-providers-file-title">Archivo de claves del servidor</h2>
                  <p data-file-state>
                    {data.file.writable
                      ? 'El archivo se puede escribir desde aquí.'
                      : 'El archivo no se puede escribir desde aquí. ' + (FILE_REASONS[data.file.reason] || '')}
                  </p>
                  {data.file.path ? (
                    <p className="bsc-set__manual" data-file-manual>
                      {'Ubicación: '}<code>{data.file.path}</code>{'.'}
                      {!data.file.writable ? <>{' Agrega las claves a mano, una línea '}<code>NOMBRE=clave</code>{' por proveedor.'}</> : null}
                    </p>
                  ) : null}
                </section>
              </details>
              <section className="bsc-set__card" data-encryption aria-labelledby="bsc-providers-encryption-title">
                <h2 id="bsc-providers-encryption-title">Clave de cifrado del módulo</h2>
                <Encryption e={data.encryption} file={data.file} busy={busy} onGenerate={generate} />
              </section>
            </div>
          )}
          <details className="bsc-set__backup" data-rotation>
            <summary>Copias de seguridad, cambio de claves y clave de cifrado</summary>
            <p>El archivo de claves está fuera de <code>wp-content</code>, así que UpdraftPlus no lo copia por omisión. No agregues la carpeta madre en «Más archivos»: arrastraría todo lo que haya junto a WordPress. Guarda las claves de los proveedores en tu gestor de contraseñas; si faltan, se vuelven a pegar aquí.</p>
            <p><strong>Guarda la clave de cifrado aparte</strong>, en un gestor de contraseñas y no junto a la copia de la base de datos. Sin ella, una restauración en otro servidor deja ilegibles los datos cifrados del chat. Esta pantalla nunca la muestra: al generarla, cópiala del archivo del servidor.</p>
            <p><strong>Si la clave no coincide con la de esta instalación.</strong> Restaura la original en <code>BSC_CHAT_ENCRYPTION_KEY</code>. Si el testigo está dañado y la clave presente es la correcta, borra la opción con <code>wp option delete bsc_chat_key_witness</code>: se vuelve a atar a la clave presente en el siguiente arranque. Si copiaste la base de producción a Local, el testigo llega con ella: usa la clave de producción o borra la opción. Con el testigo borrado, la clave presente pasa a ser la de la instalación, así que bórralo solo si estás seguro de que es la correcta.</p>
            <p><strong>Cambiar la clave de un proveedor.</strong> Genera la nueva en el panel del proveedor y pégala en «Reemplazar». La anterior deja de usarse al guardar; si el guardado falla, la anterior sigue vigente y el aviso lo dice. No cierres la clave vieja en el panel del proveedor hasta ver aquí la terminación nueva. Para volver atrás, pega otra vez la anterior.</p>
            <p><strong>Retirar una clave.</strong> «Borrar» la quita del archivo del servidor; revócala también en el panel del proveedor. Si la clave está definida en el servidor, se cambia o se retira allí.</p>
            <p><strong>La clave de cifrado no se cambia desde aquí.</strong> Cambiarla sin un procedimiento de migración deja ilegibles los datos ya cifrados y apaga el módulo. Esta pantalla solo la genera una vez en una instalación nueva. El procedimiento completo, con respaldo y verificación, está en <code>docs/chat-bsc/operacion/secretos.md</code> del repositorio.</p>
          </details>
        </>
      )}
    </div>
  );
}
