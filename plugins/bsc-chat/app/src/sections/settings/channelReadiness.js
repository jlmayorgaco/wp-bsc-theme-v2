const states = {
  simulation: 'Simulación · Sin envíos a Meta',
  verified: 'Entrada verificada · La salida depende de la pausa y los permisos',
  challenge_missing_or_expired: 'Pendiente · Verifica el webhook en Meta',
  inbound_missing_or_expired: 'Pendiente · Recibe un mensaje de texto de prueba',
  storage_unavailable: 'Bloqueado · Revisa el almacenamiento de verificaciones',
  unconfigured: 'Pendiente · Revisa identificadores y claves en Ajustes',
  disabled: 'Desactivado · Revisa la configuración del chat web',
  enabled: 'Widget habilitado',
  paused: 'Bot en pausa · El equipo puede responder',
};

export function readiness(config, channel, demo = false) {
  const state = demo ? 'simulation' : config.assistant?.channels?.[channel];
  if (demo && channel === 'web') return 'Práctica sin visitantes reales';
  return states[state] || '';
}
