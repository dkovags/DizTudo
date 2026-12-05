// Datas no fuso do navegador, sem horas.

export const DIA_MS = 864e5;

export function hoje() {
  const d = new Date();
  d.setHours(0, 0, 0, 0);
  return d;
}

// Date -> "AAAA-MM-DD"
export function ds(d) {
  return d.getFullYear() + '-' + String(d.getMonth() + 1).padStart(2, '0') + '-' + String(d.getDate()).padStart(2, '0');
}

// "AAAA-MM-DD" -> Date local
export function deISO(s) {
  return new Date(s + 'T00:00');
}

// "AAAA-MM-DD" -> "DD/MM/AAAA"
export function isoParaBR(s) {
  return String(s || '').split('-').reverse().join('/');
}

export function somarDias(d, n) {
  const r = new Date(d);
  r.setDate(r.getDate() + n);
  return r;
}

export function diasEntre(a, b) {
  return Math.round((b - a) / DIA_MS);
}
