const HELP_CONTENT = {
  empleados: {
    title: 'Ayuda — Empleados',
    items: [
      'Registre empleados con cédula válida de 11 dígitos (puede ingresar guiones; se normalizan automáticamente).',
      'Asigne cada empleado a un departamento activo. Si un departamento pasa a Inactivo después, podrá seguir editando al empleado sin perder su asignación.',
      'Puede buscar por cédula, nombre, apellido, correo o nombre del departamento.',
      'Use las casillas de selección para activar, inactivar o eliminar múltiples empleados (si tienen solicitudes asociadas no podrán eliminarse).',
    ],
  },
  departamentos: {
    title: 'Ayuda — Departamentos',
    items: [
      'Administre las áreas o departamentos solicitantes con nombres únicos.',
      'Un departamento asignado a empleados o solicitudes no puede eliminarse por integridad referencial; márquelo como Inactivo.',
      'Use las casillas de selección para acciones masivas (Activar, Inactivar o Eliminar registros sin uso).',
    ],
  },
  articulos: {
    title: 'Ayuda — Artículos',
    items: [
      'Cada artículo requiere un código único, unidad de medida y existencia entera mayor o igual a 0.',
      'El campo Marca es opcional.',
      'Las existencias aumentan automáticamente únicamente cuando se registra la recepción de mercancía en Órdenes de compra.',
    ],
  },
  proveedores: {
    title: 'Ayuda — Proveedores',
    items: [
      'Registre proveedores con RNC válido de 9 u 11 dígitos (se normalizan sin guiones).',
      'Teléfono y correo son opcionales.',
      'Los proveedores con órdenes de compra asociadas no pueden eliminarse; márquelos como Inactivo.',
    ],
  },
  solicitudes: {
    title: 'Ayuda — Solicitudes de artículos',
    items: [
      'Cree solicitudes con uno o varios artículos y sus cantidades requeridas.',
      'Solo las solicitudes en estado Pendiente pueden editarse o eliminarse.',
      'Una vez Aprobada o Rechazada, la solicitud queda bloqueada para edición.',
      'Desde una solicitud Aprobada puede generar directamente una Orden de compra con el botón de documento.',
    ],
  },
  ordenes: {
    title: 'Ayuda — Órdenes de compra',
    items: [
      'Cree órdenes directas o desde una solicitud Aprobada precargando sus artículos.',
      'Los subtotales y el total se calculan automáticamente según cantidad y costo unitario.',
      'El inventario NO cambia al crear una orden; solo se actualiza al registrar recepciones parciales o completas.',
      'No se permite recibir más unidades que las pendientes ni duplicar la misma recepción.',
    ],
  },
  consultas: {
    title: 'Ayuda — Consultas avanzadas',
    items: [
      'Seleccione el tipo de consulta: Solicitudes, Órdenes de compra, Recepciones o Inventario.',
      'Combine filtros de fecha, departamento, empleado, proveedor, artículo, estado y texto libre.',
      'Haga clic en el ícono de ojo para inspeccionar el detalle completo del documento o en Exportar CSV para descargarlo.',
    ],
  },
  reportes: {
    title: 'Ayuda — Reportes',
    items: [
      'Filtre por rango de fechas y ajuste el umbral de stock bajo para evaluar el inventario.',
      'Exporte cualquiera de las cuatro tablas resumen a CSV compatible con Excel (UTF-8).',
      'Use Imprimir / PDF para generar una vista limpia sin barras de navegación ni botones.',
    ],
  },
};

const helpModalEl = document.getElementById('helpModal');
const helpModal = helpModalEl ? new bootstrap.Modal(helpModalEl) : null;
const settingsModalEl = document.getElementById('settingsModal');
const settingsModal = settingsModalEl ? new bootstrap.Modal(settingsModalEl) : null;
const settingsForm = document.getElementById('settingsForm');

function setCookie(name, value) {
  document.cookie = `${name}=${encodeURIComponent(value)}; path=/; max-age=31536000; SameSite=Lax`;
}

function getStoredSetting(key, fallback) {
  try {
    const v = localStorage.getItem(key);
    if (v !== null && v !== '') return v;
  } catch (e) {}
  return String(fallback);
}

function openHelpModal() {
  if (!helpModal) return;
  const mod = typeof MOD !== 'undefined' ? MOD : 'empleados';
  const info = HELP_CONTENT[mod] || HELP_CONTENT.empleados;
  document.getElementById('helpModalTitle').innerHTML = `<i class="bi bi-question-circle-fill me-2"></i>${info.title}`;
  const listHtml = info.items.map(t => `<li class="mb-2">${t}</li>`).join('');
  document.getElementById('helpModalBody').innerHTML = `<ul class="mb-0 ps-3">${listHtml}</ul>`;
  helpModal.show();
}

function openSettingsModal() {
  if (!settingsModal || !settingsForm) return;
  const defPer = typeof DEFAULT_PER_PAGE !== 'undefined' ? DEFAULT_PER_PAGE : 10;
  const defStock = typeof DEFAULT_STOCK_MIN !== 'undefined' ? DEFAULT_STOCK_MIN : 25;
  settingsForm.per_page.value = getStoredSetting('sgc_per_page', defPer);
  settingsForm.stock_min.value = getStoredSetting('sgc_stock_min', defStock);
  settingsModal.show();
}

function applySettingsAndReload(perPage, stockMin) {
  try {
    localStorage.setItem('sgc_per_page', String(perPage));
    localStorage.setItem('sgc_stock_min', String(stockMin));
  } catch (e) {}
  setCookie('sgc_per_page', String(perPage));
  setCookie('sgc_stock_min', String(stockMin));

  const url = new URL(location.href);
  if (url.searchParams.has('per_page')) url.searchParams.set('per_page', String(perPage));
  if (url.searchParams.has('stock_min')) url.searchParams.set('stock_min', String(stockMin));
  if (url.searchParams.has('page')) url.searchParams.set('page', '1');
  location.href = url.toString();
}

function resetSettingsDefaults() {
  if (!settingsForm) return;
  settingsForm.per_page.value = '10';
  settingsForm.stock_min.value = '25';
  applySettingsAndReload(10, 25);
}

if (settingsForm) {
  settingsForm.addEventListener('submit', e => {
    e.preventDefault();
    const perPage = parseInt(settingsForm.per_page.value, 10) || 10;
    const stockMin = Math.max(0, parseInt(settingsForm.stock_min.value, 10) || 0);
    applySettingsAndReload(perPage, stockMin);
  });
}
