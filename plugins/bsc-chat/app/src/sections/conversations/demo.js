// Demostración de la bandeja (modo simulado). Datos ficticios en memoria con la misma forma que la API;
// nada sale de la página. Equivale a `makeDemo()` de assets/js/app.js. Se enciende con «Abrir demostración».
import { ApiError } from '../../api.js';

const NAMES = ['Sofía Ríos', 'Daniela Torres', 'María José Gil', 'Camila Vélez', 'Isabel López', 'Valentina Parra', 'Mateo García', 'Andrea Luna'];
const PREVIEWS = ['¿Me ayuda una asesora?', '¿Pueden cambiar la dirección?', '¡Perfecto! Ya hice el pago.', '¿Y cuánto tarda en llegar a Cali?', '¿Todavía tienen el de 100 ml?', 'Estoy buscando un protector solar', 'Gracias, quedo pendiente.', 'Gracias por la ayuda.'];
const STATES = ['waiting', 'waiting', 'human', 'human', 'bot', 'bot', 'bot', 'resolved'];
const TIMES = ['15:24', '15:27', '15:26', '15:20', '15:17', '15:12', '14:54', '14:20'];

export function createDemoClient(userId) {
  const day = new Date().toISOString().slice(0, 10);
  const threads = NAMES.map((name, index) => ({
    id: 'demo-' + index, display_name: name, channel: index % 2 === 1 ? 'instagram' : 'whatsapp',
    state: STATES[index], version: 1, owner_id: STATES[index] === 'human' ? userId : undefined,
    preview: PREVIEWS[index], unread: index < 2 ? 1 : 0, verified: false,
    last_at: day + 'T' + TIMES[index] + ':00Z', waiting_since: day + 'T15:18:00Z',
    reason: index === 0 ? 'Pidió una asesora' : index === 1 ? 'Cambio de dirección' : undefined,
  }));
  const messages = new Map(threads.map((thread, index) => [thread.id, (index === 0 ? [
    ['customer', '¡Hola! Vi el aceite de centella. ¿Con qué lo puedo combinar?', '15:18'],
    ['bot', '¡Hola, Sofía! Después del aceite va la espuma. ¿Te muestro los dos?', '15:19'],
    ['customer', 'Sí, porfa. ¿Cuánto cuestan juntos?', '15:20'],
    ['bot', 'Aceite $99.900 y espuma $69.900. El envío depende de tu ciudad.', '15:21'],
    ['customer', 'Tengo $150.000 de presupuesto. ¿Me ayuda una asesora?', '15:24'],
  ] : [['customer', PREVIEWS[index], TIMES[index]]]).map(([author, body, time], n) => ({
    id: thread.id + '-m' + n, thread_id: thread.id, sequence: n + 1, author, kind: 'text', body,
    delivery: author === 'customer' ? 'received' : 'delivered', at: day + 'T' + time + ':00Z',
  }))]));
  const find = (id) => {
    const thread = threads.find((item) => item.id === id);
    if (!thread) throw new ApiError(404);
    return thread;
  };
  const carts = new Map();
  const OFFERS = [
    { product_id: 1, label: 'Centella Light Cleansing Oil', variant_key: '200 ml', unit_cents: 9990000, available: true },
    { product_id: 2, label: 'Centella Ampoule Foam', variant_key: '125 ml', unit_cents: 6990000, available: true },
    { product_id: 3, label: 'Super Cica Toner', variant_key: '', unit_cents: 8900000, available: true },
  ];
  const cartOf = (id) => carts.get(id) || (id === 'demo-0' ? {
    id: 'demo-cart', thread_id: id, version: 1, status: 'quoted', currency: 'COP', delivery_cost: 'checkout', subtotal_cents: 16980000,
    lines: [
      { product: { product_id: 1, label: 'Centella Light Cleansing Oil', variant_key: '200 ml', unit_cents: 9990000, available: true }, quantity: 1, total_cents: 9990000 },
      { product: { product_id: 2, label: 'Centella Ampoule Foam', variant_key: '125 ml', unit_cents: 6990000, available: true }, quantity: 1, total_cents: 6990000 },
    ],
  } : null);

  return {
    demo: true,
    async get(path, options = {}) {
      const parts = path.split('/');
      if (path === 'products') {
        const term = String((options.query && options.query.query) || '').toLowerCase();
        return { items: OFFERS.filter((offer) => offer.label.toLowerCase().includes(term)) };
      }
      if (parts[2] === 'orders') return { items: [] };
      if (path === 'threads') return { items: threads.map((thread) => ({ ...thread })) };
      if (path === 'agents') return { items: [{ user_id: userId + 1, display_name: 'Asesora de ejemplo' }] };
      if (parts[0] === 'threads' && parts[2] === undefined) return { ...find(parts[1]) };
      if (parts[2] === 'messages') return { items: [...(messages.get(find(parts[1]).id) || [])] };
      if (parts[2] === 'cart') {
        const cart = cartOf(find(parts[1]).id);
        if (!cart) throw new ApiError(404);
        return cart;
      }
      throw new ApiError(404);
    },
    async put(path, data) {
      const [, id] = path.split('/');
      const current = cartOf(find(id).id);
      const lines = data.lines.map((line) => {
        const product = OFFERS.find((offer) => offer.product_id === line.product_id);
        return { product: { ...product }, quantity: line.quantity, total_cents: product.unit_cents * line.quantity };
      });
      const next = {
        id: 'demo-cart', thread_id: id, version: (current ? current.version : 0) + 1, status: 'quoted', currency: 'COP', delivery_cost: 'checkout',
        subtotal_cents: lines.reduce((sum, line) => sum + line.total_cents, 0), lines,
      };
      carts.set(id, next);
      return next;
    },
    async post(path, data) {
      const [, id, action, step] = path.split('/');
      const thread = find(id);
      if (action === 'cart') {
        thread.version += 1;
        if (step === 'link') return { link_id: 'demo-link', cart_version: data.cart_version, expires_at: new Date(Date.now() + 15 * 60000).toISOString(), display_host: 'tienda.demo' };
        const list = messages.get(id);
        const message = { id: id + '-m' + list.length, thread_id: id, sequence: list.length + 1, author: 'agent', actor_name: 'BSC', kind: 'link', body: '', at: new Date().toISOString(), delivery: 'pending' };
        list.push(message);
        return message;
      }
      if (action === 'read') { thread.unread = 0; return { ...thread }; }
      if (action === 'take') {
        if (thread.state !== 'waiting' && thread.state !== 'bot') throw new ApiError(409);
        thread.state = 'human';
        thread.unread = 0;
        thread.owner_id = userId;
      } else if (action === 'messages' || action === 'notes') {
        const list = messages.get(id);
        const message = {
          id: id + '-m' + list.length, thread_id: id, sequence: list.length + 1, author: 'agent', actor_name: 'BSC', kind: action === 'notes' ? 'note' : 'text',
          body: data.text, at: new Date().toISOString(), delivery: action === 'notes' ? 'internal' : 'pending',
        };
        if (action === 'messages') { list.push(message); thread.preview = data.text; thread.last_at = message.at; }
        thread.version += 1;
        return message;
      } else if (action === 'resume') {
        thread.state = 'bot';
        thread.owner_id = undefined;
      } else if (action === 'resolve') {
        thread.state = 'resolved';
      } else if (action === 'assign') {
        thread.owner_id = data.assignee_id;
      }
      thread.version += 1;
      return { ...thread };
    },
  };
}
