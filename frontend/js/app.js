const API_BASE = (() => {
  const parts = window.location.pathname.split('/frontend/');
  const rootPrefix = parts.length > 1 ? parts[0] : '/Clinic-Appointment-System';
  return `${window.location.origin}${rootPrefix}/backend/api`;
})();

async function apiRequest(endpoint, { method = 'GET', body = null, params = null } = {}) {
  const url = new URL(`${API_BASE}/${endpoint}`);
  if (params && typeof params === 'object') {
    Object.entries(params).forEach(([key, val]) => {
      if (val !== undefined && val !== null && val !== '') {
        url.searchParams.set(key, String(val));
      }
    });
  }

  const options = {
    method,
    credentials: 'include',
    headers: { 'Content-Type': 'application/json' },
  };
  if (body !== null) {
    options.body = JSON.stringify(body);
  }

  const res = await fetch(url.toString(), options);
  const data = await res.json().catch(() => ({}));
  if (!res.ok) {
    throw new Error(data.error || `Request failed (${res.status})`);
  }
  return data;
}

function redirectByRole(role) {
  const routes = {
    Patient: 'dashboard.html',
    Staff: 'staff.html',
    Receptionist: 'receptionist.html',
    Nurse: 'nurse.html',
    Doctor: 'doctor.html',
    Admin: 'admin.html',
  };
  window.location.href = routes[role] || 'dashboard.html';
}

async function getCurrentUser(requiredRoles = null) {
  try {
    const { user } = await apiRequest('auth.php', { params: { action: 'me' } });
    if (Array.isArray(requiredRoles) && requiredRoles.length > 0 && !requiredRoles.includes(user.role)) {
      redirectByRole(user.role);
      return null;
    }
    const nameEl = document.getElementById('navUserName');
    if (nameEl) {
      nameEl.textContent = `${user.full_name} (${user.role})`;
    }
    return user;
  } catch (_) {
    if (!window.location.pathname.endsWith('login.html')) {
      window.location.href = 'login.html';
    }
    return null;
  }
}

async function logoutUser() {
  try {
    await apiRequest('auth.php', { method: 'POST', params: { action: 'logout' } });
  } finally {
    window.location.href = 'login.html';
  }
}

function showAlert(id, message, type = 'error') {
  const el = document.getElementById(id);
  if (!el) return;
  el.textContent = message;
  el.className = `alert alert-${type} show`;
}

function clearAlert(id) {
  const el = document.getElementById(id);
  if (!el) return;
  el.textContent = '';
  el.className = 'alert';
}

function todayISO() {
  const d = new Date();
  const offset = d.getTimezoneOffset();
  return new Date(d.getTime() - offset * 60000).toISOString().slice(0, 10);
}

function formatTime12(timeStr) {
  if (!timeStr) return '—';
  const [hStr, mStr] = timeStr.split(':');
  let h = parseInt(hStr, 10);
  const ampm = h >= 12 ? 'PM' : 'AM';
  h = h % 12 || 12;
  return `${h}:${mStr} ${ampm}`;
}

function badgeHtml(status) {
  const safe = String(status || '').replace(/\s+/g, '-');
  return `<span class="badge badge-${safe}">${status || '—'}</span>`;
}

async function handleLogin(email, password) {
  const res = await apiRequest('auth.php', {
    method: 'POST',
    params: { action: 'login' },
    body: { email, password },
  });
  redirectByRole(res.user.role);
  return res.user;
}

async function handleRegister({ full_name, email, password, phone = '' }) {
  const res = await apiRequest('auth.php', {
    method: 'POST',
    params: { action: 'register' },
    body: { full_name, email, password, phone },
  });
  redirectByRole(res.user.role);
  return res.user;
}

async function loadPatientDashboard(status = 'all', date = '') {
  return apiRequest('dashboard.php', {
    params: { role: 'Patient', status, date },
  });
}

async function cancelAppointment(appointmentId) {
  return apiRequest('appointments.php', {
    method: 'PATCH',
    params: { action: 'cancel' },
    body: { appointment_id: appointmentId },
  });
}

async function rescheduleAppointment(appointmentId, appointmentDate, startTime) {
  return apiRequest('appointments.php', {
    method: 'PATCH',
    params: { action: 'reschedule' },
    body: {
      appointment_id: appointmentId,
      appointment_date: appointmentDate,
      start_time: startTime,
    },
  });
}

async function loadBookingCatalog() {
  return apiRequest('catalog.php');
}

async function loadAvailableSlots(doctorId, serviceId, date) {
  return apiRequest('slots.php', {
    params: { doctor_id: doctorId, service_id: serviceId, date },
  });
}

async function submitAppointmentBooking({ doctor_id, service_id, appointment_date, start_time, chief_concern = '' }) {
  return apiRequest('appointments.php', {
    method: 'POST',
    params: { action: 'book' },
    body: { doctor_id, service_id, appointment_date, start_time, chief_concern },
  });
}

async function loadStaffDashboard(date = '', status = '') {
  return apiRequest('dashboard.php', {
    params: { role: 'Staff', date, status },
  });
}

async function loadQueue(date = '', doctorId = '') {
  return apiRequest('queue.php', {
    params: { date, doctor_id: doctorId },
  });
}

async function callNextPatient(date = '', doctorId = '') {
  return apiRequest('queue.php', {
    method: 'POST',
    params: { action: 'call_next' },
    body: { date, doctor_id: doctorId ? Number(doctorId) : 0 },
  });
}

async function updateAppointmentStatus(appointmentId, status) {
  return apiRequest('queue.php', {
    method: 'PATCH',
    body: { appointment_id: appointmentId, status },
  });
}

async function registerWalkIn({ patient_name, phone = '', doctor_id, service_id, appointment_date = '', start_time = '', chief_concern = '' }) {
  return apiRequest('appointments.php', {
    method: 'POST',
    params: { action: 'walk_in' },
    body: { patient_name, phone, doctor_id, service_id, appointment_date, start_time, chief_concern },
  });
}

async function loadDoctorDashboard(date = '', doctorId = '') {
  return apiRequest('dashboard.php', {
    params: { role: 'Doctor', date, doctor_id: doctorId },
  });
}

async function setDoctorAvailability(doctorId, availabilityStatus) {
  return apiRequest('catalog.php', {
    method: 'PATCH',
    params: { type: 'doctor_availability' },
    body: { id: doctorId, availability_status: availabilityStatus },
  });
}

async function loadAdminDashboard(date = '') {
  return apiRequest('dashboard.php', {
    params: { role: 'Admin', date },
  });
}

async function createCatalogItem(type, payload) {
  return apiRequest('catalog.php', {
    method: 'POST',
    params: { type },
    body: payload,
  });
}

async function updateCatalogItem(type, payload) {
  return apiRequest('catalog.php', {
    method: 'PATCH',
    params: { type },
    body: payload,
  });
}

async function deleteSchedule(scheduleId) {
  return apiRequest('catalog.php', {
    method: 'DELETE',
    params: { type: 'schedule', id: scheduleId },
  });
}

async function loadReports({ start_date = '', end_date = '', doctor_id = '' } = {}) {
  return apiRequest('reports.php', {
    params: { start_date, end_date, doctor_id },
  });
}