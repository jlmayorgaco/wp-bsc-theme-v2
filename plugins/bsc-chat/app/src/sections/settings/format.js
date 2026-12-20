// Ayudas de formato de Ajustes y Equipo (APP04). Fechas de Colombia, igual que las pantallas PHP anteriores.

const ZONE = 'America/Bogota';

/** Fecha con año y hora, por ejemplo «19 dic 2026, 3:05 p. m.». */
export function whenYear(iso) {
  const date = new Date(iso);
  if (Number.isNaN(date.getTime())) return 'fecha desconocida';
  return new Intl.DateTimeFormat('es-CO', { timeZone: ZONE, day: 'numeric', month: 'short', year: 'numeric', hour: 'numeric', minute: '2-digit' }).format(date);
}

/** Solo la hora. */
export function clock(iso) {
  const date = new Date(iso);
  if (Number.isNaN(date.getTime())) return 'una hora desconocida';
  return new Intl.DateTimeFormat('es-CO', { timeZone: ZONE, hour: 'numeric', minute: '2-digit' }).format(date);
}

/** Duración corta: «45 s», «12 min», «2 h 5 min». */
export function duration(seconds) {
  if (seconds < 60) return seconds + ' s';
  const minutes = Math.floor(seconds / 60);
  return minutes < 60 ? minutes + ' min' : Math.floor(minutes / 60) + ' h ' + (minutes % 60) + ' min';
}
