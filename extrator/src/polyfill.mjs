// O pdf.js cria objetos de desenho ao carregar; só extraímos texto, então bastam versões mínimas.
if (typeof globalThis.DOMMatrix === 'undefined') {
  globalThis.DOMMatrix = class DOMMatrix {
    constructor(m) { const [a, b, c, d, e, f] = Array.isArray(m) && m.length >= 6 ? m : [1, 0, 0, 1, 0, 0]; Object.assign(this, { a, b, c, d, e, f }); }
    multiplySelf() { return this; } preMultiplySelf() { return this; } translate() { return this; } scale() { return this; }
    invertSelf() { return this; } translateSelf() { return this; } scaleSelf() { return this; } multiply() { return this; } inverse() { return this; }
  };
}
if (typeof globalThis.Path2D === 'undefined') globalThis.Path2D = class Path2D { addPath() {} moveTo() {} lineTo() {} bezierCurveTo() {} rect() {} closePath() {} };
if (typeof globalThis.ImageData === 'undefined') globalThis.ImageData = class ImageData { constructor(w, h) { this.width = w; this.height = h; } };
if (typeof Promise.withResolvers !== 'function') {
  Promise.withResolvers = function () { let resolve, reject; const promise = new Promise((s, j) => { resolve = s; reject = j; }); return { promise, resolve, reject }; };
}
