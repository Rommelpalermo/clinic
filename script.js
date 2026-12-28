let currentUser = null;
let currentPatientProfile = null;
let visits = [];
let lowStock = [];
let inventory = [];
let inventoryValue = 0;
let patients = [];
let appointments = [];
let notifications = [];
let unreadNotificationCount = 0;
let users = [];

let activePage = "dashboard";
let activeNotificationFilter = "all";

const APPOINTMENT_TYPE_LABELS = {
  followup: "Follow-up Check-up",
  checkup: "General Check-up",
  consultation: "Consultation",
  clearance: "Medical Clearance",
};

const NOTIFICATION_CATEGORY_LABELS = {
  followup_needed: "Follow-up Needed",
  followup_upcoming: "Upcoming Follow-up",
  followup_overdue: "Overdue Follow-up",
  appointment_update: "Appointment Update",
};

function escapeHtml(value) {
  return String(value ?? "").replace(/[&<>"']/g, (character) => ({
    "&": "&amp;",
    "<": "&lt;",
    ">": "&gt;",
    '"': "&quot;",
    "'": "&#39;",
  })[character]);
}

function defaultFutureDateTimeLocal(daysAhead = 1, hour = 9) {
  const dt = new Date();
  dt.setDate(dt.getDate() + daysAhead);
  dt.setHours(hour, 0, 0, 0);
  dt.setMinutes(dt.getMinutes() - dt.getTimezoneOffset());
  return dt.toISOString().slice(0, 16);
}

async function apiRequest(payload) {
  const options = payload
    ? { method: "POST", headers: { "Content-Type": "application/json" }, body: JSON.stringify(payload) }
    : { cache: "no-store" };
  const response = await fetch("api.php", options);
  const result = await response.json();
  if (response.status === 401) window.location.replace("login.html");
  if (!response.ok) throw new Error(result.error || "The database request failed.");
  return result;
}

function isStaffOrAdmin() {
  return currentUser && (currentUser.role === "admin" || currentUser.role === "staff");
}

function isAdmin() {
  return currentUser && currentUser.role === "admin";
}

function isPatient() {
  return currentUser && currentUser.role === "patient";
}

function switchPage(pageName) {
  const target = document.getElementById(`page-${pageName}`);
  if (!target) return;
  const navItem = document.querySelector(`.nav-item[data-page="${pageName}"]`);
  if (navItem && navItem.hidden) return;

  activePage = pageName;
  document.querySelectorAll(".nav-item").forEach((i) => i.classList.toggle("active", i.dataset.page === pageName));
  document.querySelectorAll(".page").forEach((p) => {
    p.hidden = p.id !== `page-${pageName}`;
  });
}

function applyRoleUI(user) {
  currentUser = user;
  document.getElementById("sidebarUserName").textContent = user.fullName || user.username;
  const rolePill = document.getElementById("sidebarUserRole");
  rolePill.textContent = user.role;
  rolePill.className = `role-pill role-${user.role}`;

  document.querySelectorAll("[data-roles]").forEach((el) => {
    const allowed = el.dataset.roles.split(",").map((r) => r.trim());
    el.hidden = !allowed.includes(user.role);
  });

  if (user.role === "patient") {
    document.getElementById("navAppointmentsLabel").textContent = "My Appointments";
    document.getElementById("appointmentsPageTitle").textContent = "My Appointments";
    document.getElementById("newAppointmentBtn").textContent = "+ Book Appointment";
    document.getElementById("apptPatientColHeader").hidden = true;
    switchPage("patient-home");
  } else {
    document.getElementById("navAppointmentsLabel").textContent = "Appointments";
    document.getElementById("appointmentsPageTitle").textContent = "Appointments";
    document.getElementById("newAppointmentBtn").textContent = "+ Schedule Appointment";
    document.getElementById("apptPatientColHeader").hidden = false;
    switchPage("dashboard");
  }

  document.querySelector(".logout").textContent = `⏻ Log out (${user.username})`;
}

async function loadClinicData() {
  try {
    const data = await apiRequest();
    if (data.currentUser) {
      currentUser = data.currentUser;
    }
    currentPatientProfile = data.patient || null;
    patients = data.patients || [];
    visits = data.visits || [];
    inventory = data.inventory || [];
    appointments = data.appointments || [];
    notifications = data.notifications || [];
    unreadNotificationCount = Number(data.unreadNotificationCount ?? 0);
    users = data.users || [];
    lowStock = inventory
      .filter((item) => item.status === "lowstock")
      .map((item) => ({
        name: item.name,
        type: item.category,
        qty: item.qty,
        min: item.min,
      }));
    inventoryValue = Number(data.inventoryValue || 0);

    renderNotificationBadges();
    renderNotificationPopover();
    renderNotificationsPage();
    filterAppointments();

    if (isPatient()) {
      renderPatientPortal();
    } else {
      renderVisits();
      renderStock();
      renderPatients(patients);
      renderFollowupNotifications();
      renderVisitRecords(visits);
      renderInventory(inventory);
      renderAnalytics();
      updateInventorySummary();
      updateVisitSummary();
      updateDashboardSummary();
      if (isAdmin()) {
        filterUsers();
      }
    }
  } catch (error) {
    console.error("Could not load clinic data from MySQL:", error);
  }
}

function initials(name) {
  return String(name || "?")
    .split(" ")
    .filter(Boolean)
    .map((w) => w[0])
    .slice(0, 2)
    .join("")
    .toUpperCase();
}

function renderNotificationBadges() {
  const bellBadge = document.getElementById("notifBellBadge");
  const navNotifBadge = document.getElementById("navNotifBadge");
  bellBadge.textContent = unreadNotificationCount;
  bellBadge.hidden = unreadNotificationCount === 0;
  navNotifBadge.textContent = unreadNotificationCount;
  navNotifBadge.hidden = unreadNotificationCount === 0;

  const activeApptCount = appointments.filter((a) => a.status === "pending" || a.status === "confirmed").length;
  const navApptBadge = document.getElementById("navAppointmentBadge");
  navApptBadge.textContent = activeApptCount;
  navApptBadge.hidden = activeApptCount === 0;
}

function renderNotificationPopover() {
  const list = document.getElementById("notifPopoverList");
  const preview = notifications.slice(0, 6);
  if (!preview.length) {
    list.innerHTML = '<li class="empty-state" style="padding:24px 16px;">No follow-up notifications yet.</li>';
    return;
  }
  list.innerHTML = preview
    .map(
      (n) => `
    <li class="notif-popover-item ${n.isRead ? "" : "unread"}" data-popover-notif="${escapeHtml(n.id)}" data-popover-appt="${escapeHtml(n.appointmentId || "")}">
      <div class="notif-popover-item-top">
        <strong>${escapeHtml(n.title)}</strong>
        <span class="badge ${n.category === "followup_overdue" ? "badge-overdue" : n.category === "followup_upcoming" ? "badge-type-followup" : "badge-followup"}">${escapeHtml(NOTIFICATION_CATEGORY_LABELS[n.category] || n.category)}</span>
      </div>
      <p>${escapeHtml(n.message)}</p>
      <span class="notif-popover-time">${escapeHtml(n.createdLabel)}</span>
    </li>
  `
    )
    .join("");
}

function renderNotificationsPage() {
  const list = document.getElementById("notificationsPageList");
  const filtered = notifications.filter((n) => {
    if (activeNotificationFilter === "unread") return !n.isRead;
    if (activeNotificationFilter === "followup") {
      return ["followup_needed", "followup_upcoming", "followup_overdue"].includes(n.category);
    }
    if (activeNotificationFilter === "appointment_update") {
      return n.category === "appointment_update";
    }
    return true;
  });

  document.getElementById("notificationsSubtitle").textContent =
    `${unreadNotificationCount} unread · ${notifications.length} total notification${notifications.length === 1 ? "" : "s"}`;

  if (!filtered.length) {
    list.innerHTML = '<li class="empty-state">No notifications match this filter.</li>';
    return;
  }

  list.innerHTML = filtered
    .map((n) => {
      const catBadgeClass =
        n.category === "followup_overdue"
          ? "badge-overdue"
          : n.category === "followup_upcoming"
            ? "badge-type-followup"
            : n.category === "followup_needed"
              ? "badge-followup"
              : "badge-confirmed";

      const actionButtons = [];
      if (!n.isRead) {
        actionButtons.push(
          `<button type="button" class="action-chip" data-notif-mark-read="${escapeHtml(n.id)}">Mark read</button>`
        );
      }
      if (n.category === "followup_needed" && n.patientId) {
        actionButtons.push(
          `<button type="button" class="action-chip action-chip-primary" data-notif-schedule-patient="${escapeHtml(n.patientId)}" data-notif-visit="${escapeHtml(n.visitId || "")}" data-notif-reason="${escapeHtml(n.title)}">${isPatient() ? "Book Follow-up" : "Schedule Follow-up"}</button>`
        );
      } else if (n.appointmentId) {
        actionButtons.push(
          `<button type="button" class="action-chip action-chip-primary" data-notif-go-appts="1">View Appointment</button>`
        );
      }
      if (isStaffOrAdmin() && n.patientId && n.patientEmail) {
        actionButtons.push(
          `<button type="button" class="action-chip" data-notif-email-patient="${escapeHtml(n.patientId)}" data-notif-reason="${escapeHtml(n.title)}">Email</button>`
        );
      }

      return `
      <li class="notification-item ${n.isRead ? "" : "unread"}">
        <div class="notification-body">
          <div class="notification-head">
            ${n.isRead ? "" : '<span class="unread-dot" aria-label="Unread"></span>'}
            <span class="notification-title">${escapeHtml(n.title)}</span>
            <span class="badge ${catBadgeClass}">${escapeHtml(NOTIFICATION_CATEGORY_LABELS[n.category] || n.category)}</span>
          </div>
          <p class="notification-msg">${escapeHtml(n.message)}</p>
          <div class="notification-meta">
            <span>🕒 ${escapeHtml(n.createdLabel)}</span>
            ${n.dueDateLabel ? `<span>📅 Check-up date: ${escapeHtml(n.dueDateLabel)}</span>` : ""}
            ${n.patientName && isStaffOrAdmin() ? `<span>👤 ${escapeHtml(n.patientName)} (${escapeHtml(n.patientId)})</span>` : ""}
          </div>
        </div>
        <div class="notification-actions">
          ${actionButtons.join("")}
        </div>
      </li>
    `;
    })
    .join("");
}

function renderPatientPortal() {
  const profile = currentPatientProfile;
  const displayName = profile ? profile.name : currentUser.fullName;
  document.getElementById("patientWelcomeTitle").textContent = `Welcome, ${displayName}`;
  document.getElementById("patientProfileSubtitle").textContent = profile
    ? `Student ID: ${profile.id} · ${profile.course} (${profile.year}) · Blood Type: ${profile.blood}`
    : "View your appointments, clinic visits, and follow-up check-up reminders.";

  const upcomingAppts = appointments.filter((a) => a.status === "pending" || a.status === "confirmed");
  document.getElementById("patientStatUpcoming").textContent = upcomingAppts.length;
  document.getElementById("patientStatAlerts").textContent = unreadNotificationCount;
  document.getElementById("patientStatVisits").textContent = visits.length;

  // Follow-up alerts on patient home
  const alertList = document.getElementById("patientFollowupAlertList");
  const followupNotifs = notifications
    .filter((n) => ["followup_needed", "followup_upcoming", "followup_overdue"].includes(n.category))
    .slice(0, 5);
  if (!followupNotifs.length) {
    alertList.innerHTML = '<li class="followup-empty">You have no pending follow-up check-up alerts.</li>';
  } else {
    alertList.innerHTML = followupNotifs
      .map(
        (n) => `
      <li>
        <div class="followup-details">
          <strong>${escapeHtml(n.title)} ${n.isRead ? "" : '<span class="badge badge-overdue">new</span>'}</strong>
          <span>${escapeHtml(n.message)}</span>
          <span class="followup-email">${escapeHtml(n.dueDateLabel ? `Schedule: ${n.dueDateLabel}` : n.createdLabel)}</span>
        </div>
        <div class="followup-actions">
          ${n.category === "followup_needed" ? `<button type="button" class="action-chip action-chip-primary" data-notif-schedule-patient="${escapeHtml(n.patientId)}" data-notif-visit="${escapeHtml(n.visitId || "")}" data-notif-reason="Follow-up check-up">Book Follow-up</button>` : ""}
          ${!n.isRead ? `<button type="button" class="action-chip" data-notif-mark-read="${escapeHtml(n.id)}">Mark Read</button>` : ""}
        </div>
      </li>
    `
      )
      .join("");
  }

  // Upcoming appointments on patient home
  const upcomingList = document.getElementById("patientUpcomingAppts");
  if (!upcomingAppts.length) {
    upcomingList.innerHTML = '<li class="followup-empty">No upcoming appointments. Click "Book Appointment" to schedule one.</li>';
  } else {
    upcomingList.innerHTML = upcomingAppts
      .slice(0, 5)
      .map(
        (a) => `
      <li>
        <div class="followup-details">
          <strong>${escapeHtml(APPOINTMENT_TYPE_LABELS[a.type] || a.type)} · ${escapeHtml(a.dateLabel)} at ${escapeHtml(a.timeLabel)}</strong>
          <span>${escapeHtml(a.reason)}</span>
          <span class="followup-email">Status: ${escapeHtml(a.status)}${a.attendingStaff ? ` · ${escapeHtml(a.attendingStaff)}` : ""}</span>
        </div>
        <span class="badge badge-${escapeHtml(a.status)}">${escapeHtml(a.status)}</span>
      </li>
    `
      )
      .join("");
  }

  // Recent visits on patient home
  const visitHistory = document.getElementById("patientVisitHistory");
  if (!visits.length) {
    visitHistory.innerHTML = '<li class="followup-empty" style="padding:14px 0;">No clinic visits recorded yet.</li>';
  } else {
    visitHistory.innerHTML = visits
      .slice(0, 5)
      .map(
        (v) => `
      <li>
        <div class="visit-left">
          <div class="visit-avatar">🩺</div>
          <div>
            <div class="visit-name">${escapeHtml(v.reason)}</div>
            <div class="visit-reason">Dx: ${escapeHtml(v.dx)}${v.medications ? ` · Meds: ${escapeHtml(v.medications)}` : ""}</div>
          </div>
        </div>
        <div class="visit-right">
          <span class="badge badge-${escapeHtml(v.status)}">${escapeHtml(v.status === "followup" ? "follow-up" : v.status)}</span>
          <span class="visit-date">🕐 ${escapeHtml(v.date)}</span>
        </div>
      </li>
    `
      )
      .join("");
  }
}

function updateDashboardSummary() {
  document.getElementById("statPatients").textContent = patients.length;
  const upcomingCount = appointments.filter((a) => a.status === "pending" || a.status === "confirmed").length;
  document.getElementById("statUpcomingAppts").textContent = upcomingCount;
}

function renderVisits() {
  const list = document.getElementById("visitList");
  const recent = visits.slice(0, 8);
  if (!recent.length) {
    list.innerHTML = '<li class="followup-empty">No recent visits recorded.</li>';
    return;
  }
  list.innerHTML = recent
    .map(
      (v) => `
    <li>
      <div class="visit-left">
        <div class="visit-avatar">${escapeHtml(initials(v.name))}</div>
        <div>
          <div class="visit-name">${escapeHtml(v.name)}</div>
          <div class="visit-reason">${escapeHtml(v.reason)}</div>
        </div>
      </div>
      <div class="visit-right">
        <span class="badge badge-${escapeHtml(v.severity)}">${escapeHtml(v.severity)}</span>
        <span class="visit-date">🕐 ${escapeHtml(v.date)}</span>
      </div>
    </li>
  `
    )
    .join("");
}

function renderStock() {
  const list = document.getElementById("stockList");
  if (!lowStock.length) {
    list.innerHTML = '<li class="followup-empty">All inventory items are adequately stocked.</li>';
    return;
  }
  list.innerHTML = lowStock
    .map(
      (s) => `
    <li>
      <div>
        <div class="stock-name">${escapeHtml(s.name)}</div>
        <div class="stock-type">${escapeHtml(s.type)}</div>
      </div>
      <div class="stock-right">
        <div class="stock-qty">${escapeHtml(s.qty)}</div>
        <div class="stock-min">min: ${escapeHtml(s.min)}</div>
      </div>
    </li>
  `
    )
    .join("");
}

function renderPatients(list) {
  const body = document.getElementById("patientTableBody");
  body.innerHTML = list
    .map(
      (p) => `
    <tr>
      <td>${escapeHtml(p.id)}</td>
      <td><a href="#" class="patient-link" data-patient-edit="${escapeHtml(p.id)}">${escapeHtml(p.name)}</a></td>
      <td>${escapeHtml(p.course)}</td>
      <td>${escapeHtml(p.year)}</td>
      <td>${escapeHtml(p.blood)}</td>
      <td><span class="status-${escapeHtml(p.status)}">${escapeHtml(p.status)}</span></td>
      <td><div class="patient-actions">
        <button type="button" class="edit-link" data-patient-edit="${escapeHtml(p.id)}">Edit</button>
        <button type="button" class="edit-link" data-patient-appt="${escapeHtml(p.id)}">Book Appt</button>
        <button type="button" class="edit-link" data-patient-notify="${escapeHtml(p.id)}">Notify</button>
        <button type="button" class="edit-link" data-patient-email="${escapeHtml(p.id)}" ${p.email ? "" : 'disabled title="Add an email address to this patient first"'}>Email</button>
      </div></td>
    </tr>
  `
    )
    .join("");
  document.getElementById("patientCount").textContent = `${patients.length} registered patients`;
}

function renderFollowupNotifications() {
  const followupVisits = visits.filter((visit) => visit.status === "followup");
  const followupAppts = appointments.filter(
    (appt) => appt.type === "followup" && (appt.status === "pending" || appt.status === "confirmed")
  );
  const totalCount = followupVisits.length + followupAppts.length;
  const list = document.getElementById("followupList");
  document.getElementById("followupCount").textContent = `${totalCount} follow-up item${totalCount === 1 ? "" : "s"}`;

  if (!totalCount) {
    list.innerHTML = '<li class="followup-empty">No patients currently need a follow-up check-up.</li>';
    return;
  }

  const apptItems = followupAppts.map((appt) => {
    const patient = patients.find((item) => item.id === appt.patientId);
    const urgencyBadge = appt.isOverdue
      ? '<span class="badge badge-overdue">overdue</span>'
      : appt.isDueSoon
        ? '<span class="badge badge-duesoon">due soon</span>'
        : '<span class="badge badge-type-followup">scheduled</span>';
    return `
      <li>
        <div class="followup-details">
          <strong>${escapeHtml(appt.patientName)} ${urgencyBadge}</strong>
          <span>Follow-up Check-up: ${escapeHtml(appt.reason)} · ${escapeHtml(appt.dateLabel)} at ${escapeHtml(appt.timeLabel)}</span>
          <span class="followup-email">${escapeHtml(patient?.email || "No email address on file")}</span>
        </div>
        <div class="followup-actions">
          <button type="button" class="action-chip action-chip-primary" data-followup-notify="${escapeHtml(appt.patientId)}" data-followup-appt="${escapeHtml(appt.id)}" data-followup-reason="${escapeHtml(appt.reason)}" data-followup-due="${escapeHtml(appt.inputDateTime)}">Notify In-App</button>
          <button type="button" class="action-chip" data-followup-email="${escapeHtml(appt.patientId)}" data-followup-reason="${escapeHtml(appt.reason)}" ${patient?.email ? "" : "disabled"}>Send Email</button>
        </div>
      </li>
    `;
  });

  const unscheduledVisitItems = followupVisits
    .filter((v) => !followupAppts.some((a) => a.visitId === v.id))
    .map((visit) => {
      const patient = patients.find((item) => item.id === visit.patientId);
      return `
      <li>
        <div class="followup-details">
          <strong>${escapeHtml(visit.name)} <span class="badge badge-followup">needs scheduling</span></strong>
          <span>Visit (${escapeHtml(visit.fullDate)}): ${escapeHtml(visit.reason)} · Dx: ${escapeHtml(visit.dx)}</span>
          <span class="followup-email">${escapeHtml(patient?.email || "No email address on file")}</span>
        </div>
        <div class="followup-actions">
          <button type="button" class="action-chip action-chip-primary" data-followup-schedule="${escapeHtml(visit.patientId)}" data-followup-visit="${escapeHtml(visit.id)}" data-followup-reason="${escapeHtml(visit.reason)}">Schedule Follow-up</button>
          <button type="button" class="action-chip" data-followup-notify="${escapeHtml(visit.patientId)}" data-followup-visit="${escapeHtml(visit.id)}" data-followup-reason="${escapeHtml(visit.reason)}">Notify In-App</button>
          <button type="button" class="action-chip" data-followup-email="${escapeHtml(visit.patientId)}" data-followup-reason="${escapeHtml(visit.reason)}" ${patient?.email ? "" : "disabled"}>Send Email</button>
        </div>
      </li>
    `;
    });

  list.innerHTML = [...apptItems, ...unscheduledVisitItems].join("");
}

function renderVisitRecords(list) {
  const body = document.getElementById("visitRecordList");
  if (!list.length) {
    body.innerHTML = '<li class="empty-state">No visits found.</li>';
    return;
  }
  body.innerHTML = list
    .map(
      (v) => `
    <li>
      <div class="visit-record-main">
        <div class="visit-record-top">
          <span class="visit-record-name">${escapeHtml(v.name)}</span>
          <span class="badge badge-${escapeHtml(v.severity)}">${escapeHtml(v.severity)}</span>
          <span class="badge badge-${escapeHtml(v.status)}">${escapeHtml(({ followup: "follow up needed", completed: "completed", inprogress: "in progress" })[v.status] || v.status)}</span>
        </div>
        <div class="visit-record-reason">${escapeHtml(v.reason)}</div>
        <div class="visit-record-dx">Dx: ${escapeHtml(v.dx)}${v.medications ? ` · Meds: ${escapeHtml(v.medications)}` : ""}</div>
      </div>
      <div class="visit-record-right">
        <span class="visit-record-date">🕐 ${escapeHtml(v.fullDate)}</span>
        ${
          v.status === "followup"
            ? `<div class="followup-actions">
                 <button type="button" class="action-chip action-chip-primary" data-visit-schedule="${escapeHtml(v.id)}" data-visit-patient="${escapeHtml(v.patientId)}" data-visit-reason="${escapeHtml(v.reason)}">Schedule Follow-up</button>
                 <button type="button" class="action-chip" data-visit-notify="${escapeHtml(v.id)}" data-visit-patient="${escapeHtml(v.patientId)}" data-visit-reason="${escapeHtml(v.reason)}">Notify</button>
                 <button type="button" class="action-chip action-chip-success" data-visit-complete="${escapeHtml(v.id)}">Mark Completed</button>
               </div>`
            : v.status === "inprogress"
              ? `<button type="button" class="action-chip action-chip-success" data-visit-complete="${escapeHtml(v.id)}">Mark Completed</button>`
              : ""
        }
      </div>
    </li>
  `
    )
    .join("");
  document.getElementById("visitCount").textContent = `${visits.length} total visits recorded`;
}

function renderAppointments(list) {
  const body = document.getElementById("appointmentTableBody");
  const isPat = isPatient();
  document.getElementById("appointmentCount").textContent =
    `${appointments.length} appointment${appointments.length === 1 ? "" : "s"} total`;

  if (!list.length) {
    body.innerHTML = `<tr><td colspan="${isPat ? 5 : 6}" class="empty-state">No appointments match the selected filters.</td></tr>`;
    return;
  }

  body.innerHTML = list
    .map((a) => {
      const urgencyBadge = a.isOverdue
        ? '<span class="badge badge-overdue">overdue</span>'
        : a.isDueSoon
          ? '<span class="badge badge-duesoon">due soon</span>'
          : "";

      const actionBtns = [];
      if (isStaffOrAdmin()) {
        if (a.status === "pending") {
          actionBtns.push(`<button type="button" class="action-chip action-chip-primary" data-appt-status="confirmed" data-appt-id="${escapeHtml(a.id)}">Confirm</button>`);
        }
        if (a.status === "pending" || a.status === "confirmed") {
          actionBtns.push(`<button type="button" class="action-chip" data-appt-edit="${escapeHtml(a.id)}">Reschedule</button>`);
          actionBtns.push(`<button type="button" class="action-chip action-chip-success" data-appt-status="completed" data-appt-id="${escapeHtml(a.id)}">Complete</button>`);
          actionBtns.push(`<button type="button" class="action-chip action-chip-danger" data-appt-status="cancelled" data-appt-id="${escapeHtml(a.id)}">Cancel</button>`);
          actionBtns.push(`<button type="button" class="action-chip" data-appt-notify="${escapeHtml(a.id)}">Notify</button>`);
        }
        if (a.patientEmail) {
          actionBtns.push(`<button type="button" class="action-chip" data-appt-email="${escapeHtml(a.id)}">Email</button>`);
        }
      } else {
        if (a.status === "pending" || a.status === "confirmed") {
          actionBtns.push(`<button type="button" class="action-chip action-chip-primary" data-appt-edit="${escapeHtml(a.id)}">Reschedule</button>`);
          actionBtns.push(`<button type="button" class="action-chip action-chip-danger" data-appt-status="cancelled" data-appt-id="${escapeHtml(a.id)}">Cancel</button>`);
        }
      }

      return `
      <tr>
        <td>
          <div class="appt-schedule-cell">
            <span class="appt-schedule-date">${escapeHtml(a.dateLabel)}</span>
            <span class="appt-schedule-time">🕐 ${escapeHtml(a.timeLabel)} ${urgencyBadge}</span>
          </div>
        </td>
        ${
          isPat
            ? ""
            : `<td>
                 <div class="item-name">${escapeHtml(a.patientName)}</div>
                 <div class="item-supplier">${escapeHtml(a.patientId)}</div>
               </td>`
        }
        <td><span class="badge badge-type-${escapeHtml(a.type)}">${escapeHtml(APPOINTMENT_TYPE_LABELS[a.type] || a.type)}</span></td>
        <td>
          <div class="item-name">${escapeHtml(a.reason)}</div>
          <div class="item-supplier">${escapeHtml(a.attendingStaff ? `Staff: ${a.attendingStaff}` : "Unassigned staff")}${a.notes ? ` · ${escapeHtml(a.notes)}` : ""}</div>
        </td>
        <td><span class="badge badge-${escapeHtml(a.status)}">${escapeHtml(a.status)}</span></td>
        <td><div class="appt-actions">${actionBtns.join("") || '<span class="item-supplier">—</span>'}</div></td>
      </tr>
    `;
    })
    .join("");
}

function filterAppointments() {
  const q = document.getElementById("appointmentSearchInput").value.toLowerCase();
  const typeFilter = document.getElementById("appointmentTypeFilter").value;
  const statusFilter = document.getElementById("appointmentStatusFilter").value;
  const filtered = appointments.filter(
    (a) =>
      (typeFilter === "all" || a.type === typeFilter) &&
      (statusFilter === "all" || a.status === statusFilter) &&
      (a.patientName.toLowerCase().includes(q) ||
        a.patientId.toLowerCase().includes(q) ||
        a.reason.toLowerCase().includes(q) ||
        (a.attendingStaff || "").toLowerCase().includes(q))
  );
  renderAppointments(filtered);
}

function renderUsers(list) {
  const body = document.getElementById("userTableBody");
  const activeCount = users.filter((u) => u.status === "active").length;
  document.getElementById("userCount").textContent = `${users.length} accounts (${activeCount} active)`;

  if (!list.length) {
    body.innerHTML = '<tr><td colspan="7" class="empty-state">No user accounts match the current filters.</td></tr>';
    return;
  }

  body.innerHTML = list
    .map(
      (u) => `
    <tr>
      <td>
        <div class="item-name">${escapeHtml(u.username)} ${currentUser && u.id === currentUser.id ? '<span class="badge badge-confirmed">you</span>' : ""}</div>
        <div class="item-supplier">${escapeHtml(u.email || "No email")}</div>
      </td>
      <td>${escapeHtml(u.fullName || "—")}</td>
      <td><span class="badge badge-role-${escapeHtml(u.role)}">${escapeHtml(u.role)}</span></td>
      <td>${u.patientId ? `<div class="item-name">${escapeHtml(u.patientName || u.patientId)}</div><div class="item-supplier">${escapeHtml(u.patientId)}</div>` : '<span class="item-supplier">—</span>'}</td>
      <td><span class="badge badge-${escapeHtml(u.status)}">${escapeHtml(u.status)}</span></td>
      <td><span class="item-supplier">${escapeHtml(u.lastLogin)}</span></td>
      <td><div class="patient-actions">
        <button type="button" class="edit-link" data-user-edit="${escapeHtml(u.id)}">Edit</button>
        ${currentUser && u.id === currentUser.id ? "" : `<button type="button" class="edit-link" style="color:var(--red);" data-user-delete="${escapeHtml(u.id)}">Delete</button>`}
      </div></td>
    </tr>
  `
    )
    .join("");
}

function filterUsers() {
  const q = document.getElementById("userSearchInput").value.toLowerCase();
  const roleFilter = document.getElementById("userRoleFilter").value;
  const statusFilter = document.getElementById("userStatusFilter").value;
  const filtered = users.filter(
    (u) =>
      (roleFilter === "all" || u.role === roleFilter) &&
      (statusFilter === "all" || u.status === statusFilter) &&
      (u.username.toLowerCase().includes(q) ||
        (u.fullName || "").toLowerCase().includes(q) ||
        (u.email || "").toLowerCase().includes(q) ||
        (u.patientId || "").toLowerCase().includes(q))
  );
  renderUsers(filtered);
}

function renderInventory(list) {
  const body = document.getElementById("inventoryTableBody");
  body.innerHTML = list
    .map(
      (item) => `
    <tr>
      <td>
        <div class="item-name">${escapeHtml(item.name)}</div>
        <div class="item-supplier">${escapeHtml(item.supplier)}</div>
      </td>
      <td>${escapeHtml(item.category)}</td>
      <td><span class="qty-value ${item.status === "lowstock" ? "qty-low" : ""}">${escapeHtml(item.qty)}</span> ${escapeHtml(item.unit)}</td>
      <td class="${item.warn ? "expiry-warning" : ""}">${item.warn ? "⚠ " : ""}${escapeHtml(item.expiry)}</td>
      <td><span class="status-${item.status}">${item.status === "lowstock" ? "low stock" : "in stock"}</span></td>
      <td><button type="button" class="edit-link" data-inventory-edit="${escapeHtml(item.id)}">Edit</button></td>
    </tr>
  `
    )
    .join("");
  document.getElementById("inventoryCount").textContent = `${inventory.length} medical supplies tracked`;
}

function updateInventorySummary() {
  const lowStockCount = inventory.filter((item) => item.status === "lowstock").length;
  document.getElementById("statInventory").textContent = inventory.length;
  document.getElementById("statLowStock").textContent = lowStockCount;
  document.getElementById("analyticsInventoryValue").textContent = `₱${inventoryValue.toLocaleString("en-PH")}`;
}

function filterInventory() {
  const q = document.getElementById("inventorySearchInput").value.toLowerCase();
  const category = document.getElementById("categoryFilter").value;
  const filtered = inventory.filter(
    (item) => (category === "all" || item.category === category) && item.name.toLowerCase().includes(q)
  );
  renderInventory(filtered);
}

function renderLineChart(containerId, labels, values) {
  const w = 560, h = 220, padL = 30, padB = 26, padT = 16, padR = 10;
  const max = Math.max(...values, 1);
  const stepX = (w - padL - padR) / (labels.length - 1);
  const points = values.map((v, i) => {
    const x = padL + i * stepX;
    const y = padT + (h - padT - padB) * (1 - v / max);
    return { x, y };
  });
  const gridLines = [0, 2, 4, 6, 8]
    .filter((v) => v <= max || v === 0)
    .map((v) => {
      const y = padT + (h - padT - padB) * (1 - v / max);
      return `<line class="grid-line" x1="${padL}" y1="${y}" x2="${w - padR}" y2="${y}"></line>
              <text class="axis-label" x="${padL - 8}" y="${y + 4}" text-anchor="end">${v}</text>`;
    })
    .join("");
  const labelEls = labels
    .map((lbl, i) => `<text class="axis-label" x="${points[i].x}" y="${h - 6}" text-anchor="middle">${lbl}</text>`)
    .join("");
  const linePath = points.map((p) => `${p.x},${p.y}`).join(" ");
  const dots = points.map((p) => `<circle class="trend-dot" cx="${p.x}" cy="${p.y}" r="4"></circle>`).join("");
  document.getElementById(containerId).innerHTML = `
    <svg class="line-chart-svg" viewBox="0 0 ${w} ${h}">
      ${gridLines}
      ${labelEls}
      <polyline class="trend-line" points="${linePath}"></polyline>
      ${dots}
    </svg>
  `;
}

function renderDonut(donutId, legendId, data) {
  const total = data.reduce((sum, d) => sum + d.value, 0) || 1;
  let cursor = 0;
  const stops = data
    .map((d) => {
      const start = (cursor / total) * 360;
      cursor += d.value;
      const end = (cursor / total) * 360;
      return `${d.color} ${start}deg ${end}deg`;
    })
    .join(", ");
  document.getElementById(donutId).style.background = `conic-gradient(${stops})`;
  document.getElementById(legendId).innerHTML = data
    .map((d) => `<li><span class="legend-dot" style="background:${d.color}"></span>${escapeHtml(d.label)} ${Math.round((d.value / total) * 100)}%</li>`)
    .join("");
}

function renderBarChart(listId, data) {
  const max = Math.max(...data.map((d) => d.count), 4);
  document.getElementById(listId).innerHTML = data
    .map(
      (d) => `
    <li class="bar-row">
      <span class="bar-label">${escapeHtml(d.label)}</span>
      <div class="bar-track"><div class="bar-fill" style="width:${(d.count / max) * 100}%"></div></div>
    </li>
  `
    )
    .join("");
}

function renderAnalytics() {
  document.getElementById("analyticsTotalVisits").textContent = visits.length;
  document.getElementById("analyticsActivePatients").textContent = patients.length;
  document.getElementById("analyticsLowStock").textContent = inventory.filter((i) => i.status === "lowstock").length;

  renderLineChart("visitTrendChart", ["Apr", "May", "Jun", "Jul", "Aug", "Sep"], [0, visits.length, 0, 0, 0, 0]);

  const severityCounts = { mild: 0, moderate: 0, severe: 0 };
  visits.forEach((v) => {
    if (severityCounts[v.severity] !== undefined) severityCounts[v.severity]++;
  });
  renderDonut("severityDonut", "severityLegend", [
    { label: "mild", value: severityCounts.mild, color: "#2563eb" },
    { label: "moderate", value: severityCounts.moderate, color: "#16a34a" },
    { label: "severe", value: severityCounts.severe, color: "#f59e0b" },
  ]);

  renderBarChart("complaintsBarList", visits.slice(0, 8).map((v) => ({ label: v.reason, count: 1 })));

  const categoryTotals = {};
  inventory.forEach((i) => {
    categoryTotals[i.category] = (categoryTotals[i.category] || 0) + i.qty;
  });
  const categoryColors = {
    Medication: "#9333ea",
    Ppe: "#f59e0b",
    "First Aid": "#dc2626",
    Equipment: "#16a34a",
    Consumable: "#2563eb",
  };
  const categoryData = Object.entries(categoryTotals)
    .sort((a, b) => b[1] - a[1])
    .map(([label, value]) => ({ label, value, color: categoryColors[label] || "#94a3b8" }));
  renderDonut("categoryDonut", "categoryLegend", categoryData);
}

function updateVisitSummary() {
  const today = new Date();
  today.setMinutes(today.getMinutes() - today.getTimezoneOffset());
  const todayKey = today.toISOString().slice(0, 10);
  document.getElementById("statVisits").textContent = visits.filter((visit) => visit.dateKey === todayKey).length;
}

/* ==================== Notification Bell & Actions ==================== */
const notifBellBtn = document.getElementById("notifBellBtn");
const notifPopover = document.getElementById("notifPopover");

notifBellBtn.addEventListener("click", (event) => {
  event.stopPropagation();
  const isOpen = !notifPopover.hidden;
  notifPopover.hidden = isOpen;
  notifBellBtn.setAttribute("aria-expanded", String(!isOpen));
});

document.addEventListener("click", (event) => {
  if (!notifPopover.hidden && !event.target.closest(".notif-bell-wrap")) {
    notifPopover.hidden = true;
    notifBellBtn.setAttribute("aria-expanded", "false");
  }
});

async function markNotificationRead(id) {
  await apiRequest({ type: "notification", action: "mark-read", id: Number(id) });
  await loadClinicData();
}

async function markAllNotificationsRead() {
  await apiRequest({ type: "notification", action: "mark-all-read" });
  await loadClinicData();
}

document.getElementById("popoverMarkAllRead").addEventListener("click", async () => {
  try {
    await markAllNotificationsRead();
  } catch (error) {
    alert(error.message);
  }
});

document.getElementById("markAllNotificationsRead").addEventListener("click", async () => {
  try {
    await markAllNotificationsRead();
  } catch (error) {
    alert(error.message);
  }
});

document.getElementById("popoverViewAll").addEventListener("click", () => {
  notifPopover.hidden = true;
  notifBellBtn.setAttribute("aria-expanded", "false");
  switchPage("notifications");
});

document.getElementById("notifPopoverList").addEventListener("click", async (event) => {
  const item = event.target.closest("[data-popover-notif]");
  if (!item) return;
  const notifId = item.dataset.popoverNotif;
  const hasAppt = Boolean(item.dataset.popoverAppt);
  notifPopover.hidden = true;
  notifBellBtn.setAttribute("aria-expanded", "false");
  try {
    await markNotificationRead(notifId);
  } catch (err) {
    console.error(err);
  }
  switchPage(hasAppt ? "appointments" : "notifications");
});

document.getElementById("notificationFilterPills").addEventListener("click", (event) => {
  const pill = event.target.closest("[data-notif-filter]");
  if (!pill) return;
  activeNotificationFilter = pill.dataset.notifFilter;
  document.querySelectorAll(".filter-pill").forEach((p) => p.classList.toggle("active", p === pill));
  renderNotificationsPage();
});

async function handleNotificationActionClick(event) {
  const markBtn = event.target.closest("[data-notif-mark-read]");
  if (markBtn) {
    try {
      await markNotificationRead(markBtn.dataset.notifMarkRead);
    } catch (error) {
      alert(error.message);
    }
    return;
  }
  const schedBtn = event.target.closest("[data-notif-schedule-patient]");
  if (schedBtn) {
    openAppointmentModal({
      patientId: schedBtn.dataset.notifSchedulePatient,
      visitId: schedBtn.dataset.notifVisit ? Number(schedBtn.dataset.notifVisit) : null,
      type: "followup",
      reason: "Follow-up check-up",
    });
    return;
  }
  const goAppts = event.target.closest("[data-notif-go-appts]");
  if (goAppts) {
    switchPage("appointments");
    return;
  }
  const emailBtn = event.target.closest("[data-notif-email-patient]");
  if (emailBtn) {
    const patient = patients.find((p) => p.id === emailBtn.dataset.notifEmailPatient);
    if (patient) openEmailNotification(patient, emailBtn.dataset.notifReason || "follow-up check-up");
  }
}

document.getElementById("notificationsPageList").addEventListener("click", handleNotificationActionClick);
document.getElementById("patientFollowupAlertList").addEventListener("click", handleNotificationActionClick);

/* ==================== Send In-App Follow-up Notice Modal ==================== */
const sendFollowupNotifModal = document.getElementById("sendFollowupNotifModal");
const sendFollowupNotifForm = document.getElementById("sendFollowupNotifForm");
const notifTargetPatient = document.getElementById("notifTargetPatient");
let notifContextVisitId = null;
let notifContextAppointmentId = null;

function populateSelectWithPatients(selectEl, placeholder = "Select patient") {
  selectEl.replaceChildren(new Option(placeholder, ""));
  patients.forEach((p) => {
    selectEl.add(new Option(`${p.name} (${p.id})`, p.id));
  });
}

function openSendFollowupNotifModal(preset = {}) {
  populateSelectWithPatients(notifTargetPatient);
  sendFollowupNotifForm.reset();
  notifContextVisitId = preset.visitId || null;
  notifContextAppointmentId = preset.appointmentId || null;
  if (preset.patientId) notifTargetPatient.value = preset.patientId;
  document.getElementById("notifTitleInput").value = preset.title || "Follow-up check-up reminder";
  document.getElementById("notifDueDateInput").value = preset.dueDate || "";
  document.getElementById("notifMessageInput").value =
    preset.message ||
    `Please visit Trimex Colleges Clinic for your follow-up check-up${preset.reason ? ` regarding ${preset.reason}` : ""}. You can confirm or book your preferred slot in your Appointments tab.`;
  const feedback = document.getElementById("sendFollowupNotifFeedback");
  feedback.textContent = "";
  feedback.className = "email-feedback";
  const btn = document.getElementById("submitSendFollowupNotif");
  btn.disabled = false;
  btn.textContent = "Send Notice";
  sendFollowupNotifModal.classList.add("open");
  notifTargetPatient.focus();
}

function closeSendFollowupNotifModal() {
  sendFollowupNotifModal.classList.remove("open");
  sendFollowupNotifForm.reset();
  notifContextVisitId = null;
  notifContextAppointmentId = null;
}

document.getElementById("openSendNoticeBtn").addEventListener("click", () => openSendFollowupNotifModal());
document.getElementById("closeSendFollowupNotif").addEventListener("click", closeSendFollowupNotifModal);
document.getElementById("cancelSendFollowupNotif").addEventListener("click", closeSendFollowupNotifModal);
sendFollowupNotifModal.addEventListener("click", (e) => {
  if (e.target === sendFollowupNotifModal) closeSendFollowupNotifModal();
});

sendFollowupNotifForm.addEventListener("submit", async (event) => {
  event.preventDefault();
  const feedback = document.getElementById("sendFollowupNotifFeedback");
  const btn = document.getElementById("submitSendFollowupNotif");
  btn.disabled = true;
  feedback.className = "email-feedback";
  feedback.textContent = "Sending notification...";
  try {
    await apiRequest({
      type: "notification",
      action: "send-followup",
      patientId: notifTargetPatient.value,
      visitId: notifContextVisitId,
      appointmentId: notifContextAppointmentId,
      title: document.getElementById("notifTitleInput").value.trim(),
      dueDate: document.getElementById("notifDueDateInput").value,
      message: document.getElementById("notifMessageInput").value.trim(),
    });
    feedback.classList.add("success");
    feedback.textContent = "Follow-up check-up notification sent to the patient's portal.";
    btn.textContent = "Sent";
    await loadClinicData();
  } catch (error) {
    feedback.classList.add("error");
    feedback.textContent = error.message;
    btn.disabled = false;
  }
});

/* ==================== Appointments Modal & Table ==================== */
const appointmentModal = document.getElementById("appointmentModal");
const appointmentForm = document.getElementById("appointmentForm");
const apptPatientSelect = document.getElementById("apptPatient");
let editingAppointmentId = null;
let linkedVisitIdForAppt = null;

function openAppointmentModal(preset = {}) {
  editingAppointmentId = preset.id || null;
  linkedVisitIdForAppt = preset.visitId || null;
  appointmentForm.reset();

  const isPat = isPatient();
  document.getElementById("apptPatientRow").hidden = isPat;
  document.getElementById("apptStaffRow").hidden = isPat;
  document.getElementById("apptStatusRow").hidden = isPat;
  apptPatientSelect.required = !isPat;

  if (!isPat) {
    populateSelectWithPatients(apptPatientSelect);
    if (preset.patientId) apptPatientSelect.value = preset.patientId;
    apptPatientSelect.disabled = Boolean(editingAppointmentId);
  }

  document.getElementById("apptType").value = preset.type || "followup";
  document.getElementById("apptDateTime").value = preset.inputDateTime || defaultFutureDateTimeLocal(1, 9);
  document.getElementById("apptStaff").value = preset.attendingStaff || (currentUser && !isPat ? currentUser.fullName : "");
  document.getElementById("apptStatus").value = preset.status || "confirmed";
  document.getElementById("apptReason").value = preset.reason || "";
  document.getElementById("apptNotes").value = preset.notes || "";

  document.getElementById("appointmentModalTitle").textContent = editingAppointmentId
    ? "Reschedule / Edit Appointment"
    : isPat
      ? "Book Clinic Appointment"
      : "Schedule Appointment";
  document.getElementById("saveAppointmentBtn").textContent = editingAppointmentId
    ? "Save Changes"
    : isPat
      ? "Request Appointment"
      : "Schedule Appointment";

  appointmentModal.classList.add("open");
  (isPat ? document.getElementById("apptType") : apptPatientSelect).focus();
}

function closeAppointmentModal() {
  appointmentModal.classList.remove("open");
  appointmentForm.reset();
  editingAppointmentId = null;
  linkedVisitIdForAppt = null;
  apptPatientSelect.disabled = false;
}

document.getElementById("newAppointmentBtn").addEventListener("click", () => openAppointmentModal());
document.getElementById("dashboardScheduleApptBtn").addEventListener("click", () => openAppointmentModal());
document.getElementById("patientBookApptBtn").addEventListener("click", () => openAppointmentModal());
document.getElementById("closeAppointmentModal").addEventListener("click", closeAppointmentModal);
document.getElementById("cancelAppointmentModal").addEventListener("click", closeAppointmentModal);
appointmentModal.addEventListener("click", (e) => {
  if (e.target === appointmentModal) closeAppointmentModal();
});

appointmentForm.addEventListener("submit", async (event) => {
  event.preventDefault();
  const payload = {
    type: "appointment",
    action: editingAppointmentId ? "update" : "create",
    id: editingAppointmentId,
    patientId: isPatient() ? currentUser.patientId : apptPatientSelect.value,
    visitId: linkedVisitIdForAppt,
    appointmentType: document.getElementById("apptType").value,
    appointmentDate: document.getElementById("apptDateTime").value,
    attendingStaff: document.getElementById("apptStaff").value.trim(),
    status: document.getElementById("apptStatus").value,
    reason: document.getElementById("apptReason").value.trim(),
    notes: document.getElementById("apptNotes").value.trim(),
  };
  try {
    await apiRequest(payload);
    await loadClinicData();
    closeAppointmentModal();
  } catch (error) {
    alert(`Could not save appointment: ${error.message}`);
  }
});

document.getElementById("appointmentSearchInput").addEventListener("input", filterAppointments);
document.getElementById("appointmentTypeFilter").addEventListener("change", filterAppointments);
document.getElementById("appointmentStatusFilter").addEventListener("change", filterAppointments);

document.getElementById("appointmentTableBody").addEventListener("click", async (event) => {
  const statusBtn = event.target.closest("[data-appt-status]");
  if (statusBtn) {
    const newStatus = statusBtn.dataset.apptStatus;
    const id = Number(statusBtn.dataset.apptId);
    if (newStatus === "cancelled" && !confirm("Cancel this appointment?")) return;
    try {
      await apiRequest({ type: "appointment", action: "status", id, status: newStatus });
      await loadClinicData();
    } catch (error) {
      alert(`Could not update appointment status: ${error.message}`);
    }
    return;
  }

  const editBtn = event.target.closest("[data-appt-edit]");
  if (editBtn) {
    const appt = appointments.find((a) => String(a.id) === editBtn.dataset.apptEdit);
    if (appt) openAppointmentModal(appt);
    return;
  }

  const notifyBtn = event.target.closest("[data-appt-notify]");
  if (notifyBtn) {
    const appt = appointments.find((a) => String(a.id) === notifyBtn.dataset.apptNotify);
    if (appt) {
      openSendFollowupNotifModal({
        patientId: appt.patientId,
        appointmentId: appt.id,
        title: appt.type === "followup" ? "Follow-up check-up reminder" : "Clinic appointment reminder",
        dueDate: appt.inputDateTime,
        message: `Reminder: Your ${APPOINTMENT_TYPE_LABELS[appt.type] || appt.type} (${appt.reason}) is scheduled on ${appt.dateLabel} at ${appt.timeLabel}.`,
      });
    }
    return;
  }

  const emailBtn = event.target.closest("[data-appt-email]");
  if (emailBtn) {
    const appt = appointments.find((a) => String(a.id) === emailBtn.dataset.apptEmail);
    const patient = appt && patients.find((p) => p.id === appt.patientId);
    if (patient) openEmailNotification(patient, `${appt.reason} (${appt.dateLabel} at ${appt.timeLabel})`);
  }
});

/* ==================== Users Management (Admin) ==================== */
const userModal = document.getElementById("userModal");
const userForm = document.getElementById("userForm");
const uRoleSelect = document.getElementById("uRole");
const uPatientRow = document.getElementById("uPatientRow");
const uPatientSelect = document.getElementById("uPatientId");
let editingUserId = null;

function toggleUserPatientRow() {
  const needsPatient = uRoleSelect.value === "patient";
  uPatientRow.hidden = !needsPatient;
  uPatientSelect.required = needsPatient;
}

uRoleSelect.addEventListener("change", toggleUserPatientRow);

uPatientSelect.addEventListener("change", () => {
  const selected = patients.find((p) => p.id === uPatientSelect.value);
  if (!selected) return;
  const fullNameInput = document.getElementById("uFullName");
  const emailInput = document.getElementById("uEmail");
  if (!fullNameInput.value.trim()) fullNameInput.value = selected.name;
  if (!emailInput.value.trim() && selected.email) emailInput.value = selected.email;
});

function openUserModal(user = null) {
  editingUserId = user ? user.id : null;
  userForm.reset();
  populateSelectWithPatients(uPatientSelect, "Select registered patient");
  const feedback = document.getElementById("userModalFeedback");
  feedback.textContent = "";
  feedback.className = "email-feedback";

  const usernameInput = document.getElementById("uUsername");
  const passwordInput = document.getElementById("uPassword");
  const passwordLabel = document.getElementById("uPasswordLabel");

  if (user) {
    usernameInput.value = user.username;
    usernameInput.readOnly = true;
    document.getElementById("uFullName").value = user.fullName || "";
    document.getElementById("uRole").value = user.role;
    document.getElementById("uStatus").value = user.status;
    uPatientSelect.value = user.patientId || "";
    document.getElementById("uEmail").value = user.email || "";
    passwordInput.required = false;
    passwordInput.placeholder = "Leave blank to keep current password";
    passwordLabel.textContent = "Reset Password (optional)";
    document.getElementById("userModalTitle").textContent = "Edit User Account";
    document.getElementById("saveUserBtn").textContent = "Save Changes";
  } else {
    usernameInput.readOnly = false;
    document.getElementById("uRole").value = "staff";
    document.getElementById("uStatus").value = "active";
    passwordInput.required = true;
    passwordInput.placeholder = "Min. 8 characters (12 for Admin)";
    passwordLabel.textContent = "Password *";
    document.getElementById("userModalTitle").textContent = "Add User Account";
    document.getElementById("saveUserBtn").textContent = "Create User";
  }

  toggleUserPatientRow();
  userModal.classList.add("open");
  (user ? document.getElementById("uFullName") : usernameInput).focus();
}

function closeUserModal() {
  userModal.classList.remove("open");
  userForm.reset();
  editingUserId = null;
  document.getElementById("uUsername").readOnly = false;
}

document.getElementById("addUserBtn").addEventListener("click", () => openUserModal());
document.getElementById("closeUserModal").addEventListener("click", closeUserModal);
document.getElementById("cancelUserModal").addEventListener("click", closeUserModal);
userModal.addEventListener("click", (e) => {
  if (e.target === userModal) closeUserModal();
});

userForm.addEventListener("submit", async (event) => {
  event.preventDefault();
  const feedback = document.getElementById("userModalFeedback");
  feedback.textContent = "";
  feedback.className = "email-feedback";

  const payload = {
    type: "user",
    action: editingUserId ? "update" : "create",
    id: editingUserId,
    username: document.getElementById("uUsername").value.trim(),
    fullName: document.getElementById("uFullName").value.trim(),
    email: document.getElementById("uEmail").value.trim(),
    role: uRoleSelect.value,
    status: document.getElementById("uStatus").value,
    patientId: uRoleSelect.value === "patient" ? uPatientSelect.value : null,
    password: document.getElementById("uPassword").value,
  };

  try {
    await apiRequest(payload);
    await loadClinicData();
    closeUserModal();
  } catch (error) {
    feedback.classList.add("error");
    feedback.textContent = error.message;
  }
});

document.getElementById("userSearchInput").addEventListener("input", filterUsers);
document.getElementById("userRoleFilter").addEventListener("change", filterUsers);
document.getElementById("userStatusFilter").addEventListener("change", filterUsers);

document.getElementById("userTableBody").addEventListener("click", async (event) => {
  const editBtn = event.target.closest("[data-user-edit]");
  if (editBtn) {
    const user = users.find((u) => String(u.id) === editBtn.dataset.userEdit);
    if (user) openUserModal(user);
    return;
  }
  const deleteBtn = event.target.closest("[data-user-delete]");
  if (deleteBtn) {
    const user = users.find((u) => String(u.id) === deleteBtn.dataset.userDelete);
    if (!user) return;
    if (!confirm(`Delete user account "${user.username}"? This cannot be undone.`)) return;
    try {
      await apiRequest({ type: "user", action: "delete", id: user.id });
      await loadClinicData();
    } catch (error) {
      alert(`Could not delete user: ${error.message}`);
    }
  }
});

/* ==================== Inventory Modal ==================== */
document.getElementById("inventorySearchInput").addEventListener("input", filterInventory);
document.getElementById("categoryFilter").addEventListener("change", filterInventory);
const addItemModal = document.getElementById("addItemModal");
const addItemForm = document.getElementById("addItemForm");
let editingInventoryId = null;

function closeAddItemModal() {
  addItemModal.classList.remove("open");
  addItemForm.reset();
  editingInventoryId = null;
}

function openAddItemModal() {
  editingInventoryId = null;
  addItemForm.reset();
  document.getElementById("addItemTitle").textContent = "Add Inventory Item";
  document.getElementById("saveInventoryButton").textContent = "Add Item";
  addItemModal.classList.add("open");
  document.getElementById("itemName").focus();
}

function openInventoryEdit(item) {
  editingInventoryId = item.id;
  document.getElementById("itemName").value = item.name;
  document.getElementById("itemCategory").value = item.category;
  document.getElementById("itemUnit").value = item.unit;
  document.getElementById("itemQuantity").value = item.qty;
  document.getElementById("itemMinimum").value = item.min;
  document.getElementById("itemCost").value = item.unitCost;
  document.getElementById("itemExpiry").value = item.expiryDate || "";
  document.getElementById("itemLocation").value = item.location || "";
  document.getElementById("itemSupplier").value = item.supplier || "";
  document.getElementById("itemDescription").value = item.description || "";
  document.getElementById("addItemTitle").textContent = "Edit Item";
  document.getElementById("saveInventoryButton").textContent = "Save Changes";
  addItemModal.classList.add("open");
  document.getElementById("itemName").focus();
}

document.getElementById("addItemBtn").addEventListener("click", openAddItemModal);
document.getElementById("closeAddItemModal").addEventListener("click", closeAddItemModal);
document.getElementById("cancelAddItem").addEventListener("click", closeAddItemModal);
addItemModal.addEventListener("click", (event) => {
  if (event.target === addItemModal) closeAddItemModal();
});

document.getElementById("inventoryTableBody").addEventListener("click", (event) => {
  const editButton = event.target.closest("[data-inventory-edit]");
  if (!editButton) return;
  const item = inventory.find((row) => String(row.id) === editButton.dataset.inventoryEdit);
  if (item) openInventoryEdit(item);
});

addItemForm.addEventListener("submit", async (event) => {
  event.preventDefault();
  const payload = {
    type: "inventory",
    action: editingInventoryId ? "update" : "create",
    id: editingInventoryId,
    name: document.getElementById("itemName").value.trim(),
    category: document.getElementById("itemCategory").value,
    unit: document.getElementById("itemUnit").value,
    qty: Number(document.getElementById("itemQuantity").value),
    min: Number(document.getElementById("itemMinimum").value),
    unitCost: Number(document.getElementById("itemCost").value),
    expiryDate: document.getElementById("itemExpiry").value,
    location: document.getElementById("itemLocation").value.trim(),
    supplier: document.getElementById("itemSupplier").value.trim(),
    description: document.getElementById("itemDescription").value.trim(),
  };

  try {
    await apiRequest(payload);
    await loadClinicData();
    closeAddItemModal();
  } catch (error) {
    alert(`Could not ${editingInventoryId ? "update" : "save"} inventory item: ${error.message}`);
  }
});

/* ==================== Visits Modal & Actions ==================== */
const newVisitModal = document.getElementById("newVisitModal");
const newVisitForm = document.getElementById("newVisitForm");
const visitPatientSelect = document.getElementById("visitPatient");
const visitStatusSelect = document.getElementById("visitStatus");
const visitFollowupDateRow = document.getElementById("visitFollowupDateRow");
const visitFollowupHint = document.getElementById("visitFollowupHint");

function toggleVisitFollowupFields() {
  const isFollowup = visitStatusSelect.value === "followup";
  visitFollowupDateRow.hidden = !isFollowup;
  visitFollowupHint.hidden = !isFollowup;
  if (!isFollowup) {
    document.getElementById("visitFollowupDate").value = "";
  }
}

visitStatusSelect.addEventListener("change", toggleVisitFollowupFields);

function populateVisitPatients() {
  populateSelectWithPatients(visitPatientSelect);
}

function openNewVisitModal() {
  populateVisitPatients();
  renderMedicationRequestRows();
  toggleVisitFollowupFields();
  if (currentUser && !document.getElementById("visitStaff").value) {
    document.getElementById("visitStaff").value = currentUser.fullName || "";
  }
  newVisitModal.classList.add("open");
  visitPatientSelect.focus();
}

function closeNewVisitModal() {
  newVisitModal.classList.remove("open");
  newVisitForm.reset();
  toggleVisitFollowupFields();
  document.getElementById("medicationRequestList").replaceChildren();
}

document.getElementById("newVisitBtn").addEventListener("click", openNewVisitModal);
document.getElementById("newVisitBtn2").addEventListener("click", openNewVisitModal);
document.getElementById("closeNewVisitModal").addEventListener("click", closeNewVisitModal);
document.getElementById("cancelNewVisit").addEventListener("click", closeNewVisitModal);
newVisitModal.addEventListener("click", (event) => {
  if (event.target === newVisitModal) closeNewVisitModal();
});

const medicationRequestList = document.getElementById("medicationRequestList");
const addMedicationRequestButton = document.getElementById("addMedicationRequest");

function availableMedicationItems() {
  return inventory.filter((item) => item.category === "Medication" && Number(item.qty) > 0);
}

function renderMedicationRequestRows() {
  const available = availableMedicationItems();
  const noStock = available.length === 0;
  addMedicationRequestButton.disabled = noStock;
  document.getElementById("medicationStockMessage").hidden = !noStock;
}

function addMedicationRequestRow() {
  const available = availableMedicationItems();
  if (!available.length) return;
  const options = available
    .map((item) => `<option value="${escapeHtml(item.id)}">${escapeHtml(item.name)} (${escapeHtml(item.qty)} available)</option>`)
    .join("");
  medicationRequestList.insertAdjacentHTML(
    "beforeend",
    `
    <div class="medication-request-row">
      <select class="medication-item-select" aria-label="Medication" required>
        <option value="" disabled selected>Select medication</option>
        ${options}
      </select>
      <input class="medication-quantity" type="number" min="1" step="1" value="1" aria-label="Quantity" required>
      <button type="button" class="medication-remove-button" aria-label="Remove medication">×</button>
    </div>
  `
  );
  const row = medicationRequestList.lastElementChild;
  const select = row.querySelector(".medication-item-select");
  const quantity = row.querySelector(".medication-quantity");
  select.addEventListener("change", () => {
    const selectedItem = available.find((item) => String(item.id) === select.value);
    quantity.max = selectedItem ? selectedItem.qty : "";
    if (selectedItem && Number(quantity.value) > Number(selectedItem.qty)) {
      quantity.value = selectedItem.qty;
    }
  });
  row.querySelector(".medication-remove-button").addEventListener("click", () => row.remove());
  select.focus();
}

addMedicationRequestButton.addEventListener("click", addMedicationRequestRow);

newVisitForm.addEventListener("submit", async (event) => {
  event.preventDefault();
  const medicationRequests = [...medicationRequestList.querySelectorAll(".medication-request-row")].map((row) => ({
    itemId: Number(row.querySelector(".medication-item-select").value),
    quantity: Number(row.querySelector(".medication-quantity").value),
  }));
  const payload = {
    type: "visit",
    patientId: visitPatientSelect.value,
    reason: document.getElementById("visitComplaint").value.trim(),
    severity: document.getElementById("visitSeverity").value,
    dx: document.getElementById("visitDiagnosis").value.trim() || "Not recorded",
    status: visitStatusSelect.value,
    followupDate: visitStatusSelect.value === "followup" ? document.getElementById("visitFollowupDate").value : "",
    attendingStaff: document.getElementById("visitStaff").value.trim(),
    vitals: {
      temperature: document.getElementById("visitTemperature").value,
      bloodPressure: document.getElementById("visitBloodPressure").value.trim(),
      pulse: document.getElementById("visitPulse").value,
      respiratoryRate: document.getElementById("visitRespRate").value,
      weight: document.getElementById("visitWeight").value,
    },
    treatment: document.getElementById("visitTreatment").value.trim(),
    medicationRequests,
    notes: document.getElementById("visitNotes").value.trim(),
  };
  try {
    await apiRequest(payload);
    await loadClinicData();
    closeNewVisitModal();
  } catch (error) {
    alert(`Could not save visit: ${error.message}`);
  }
});

document.getElementById("visitRecordList").addEventListener("click", async (event) => {
  const schedBtn = event.target.closest("[data-visit-schedule]");
  if (schedBtn) {
    openAppointmentModal({
      patientId: schedBtn.dataset.visitPatient,
      visitId: Number(schedBtn.dataset.visitSchedule),
      type: "followup",
      reason: `Follow-up check-up: ${schedBtn.dataset.visitReason}`,
    });
    return;
  }
  const notifyBtn = event.target.closest("[data-visit-notify]");
  if (notifyBtn) {
    openSendFollowupNotifModal({
      patientId: notifyBtn.dataset.visitPatient,
      visitId: Number(notifyBtn.dataset.visitNotify),
      reason: notifyBtn.dataset.visitReason,
    });
    return;
  }
  const completeBtn = event.target.closest("[data-visit-complete]");
  if (completeBtn) {
    try {
      await apiRequest({
        type: "visit",
        action: "update-status",
        id: Number(completeBtn.dataset.visitComplete),
        status: "completed",
      });
      await loadClinicData();
    } catch (error) {
      alert(`Could not update visit status: ${error.message}`);
    }
  }
});

/* ==================== Patients Search, Modal & Email ==================== */
document.getElementById("searchInput").addEventListener("input", (e) => {
  const q = e.target.value.toLowerCase();
  const filtered = patients.filter(
    (p) => p.name.toLowerCase().includes(q) || p.id.toLowerCase().includes(q) || p.course.toLowerCase().includes(q)
  );
  renderPatients(filtered);
});

function filterVisitRecords() {
  const q = document.getElementById("visitSearchInput").value.toLowerCase();
  const severity = document.getElementById("severityFilter").value;
  const filtered = visits.filter(
    (v) =>
      (severity === "all" || v.severity === severity) &&
      (v.name.toLowerCase().includes(q) || v.reason.toLowerCase().includes(q) || v.dx.toLowerCase().includes(q))
  );
  renderVisitRecords(filtered);
}

document.getElementById("visitSearchInput").addEventListener("input", filterVisitRecords);
document.getElementById("severityFilter").addEventListener("change", filterVisitRecords);

const registerModal = document.getElementById("registerModal");
const registerForm = document.getElementById("registerForm");
let editingPatientId = null;

function openModal() {
  editingPatientId = null;
  registerForm.reset();
  document.getElementById("registerModalTitle").textContent = "Register Patient";
  document.getElementById("savePatientButton").textContent = "Register Patient";
  document.getElementById("fId").readOnly = false;
  registerModal.classList.add("open");
}

function openPatientEdit(patient) {
  editingPatientId = patient.id;
  document.getElementById("fId").value = patient.id;
  document.getElementById("fId").readOnly = true;
  const nameParts = patient.name.trim().split(/\s+/);
  document.getElementById("fFirstName").value = patient.firstName || nameParts.slice(0, -1).join(" ") || patient.name;
  document.getElementById("fLastName").value = patient.lastName || nameParts.slice(-1)[0] || "";
  document.getElementById("fDateOfBirth").value = patient.dateOfBirth || "";
  document.getElementById("fGender").value = patient.gender || "";
  document.getElementById("fContactNumber").value = patient.contactNumber || "";
  document.getElementById("fEmail").value = patient.email || "";
  document.getElementById("fCourse").value = patient.course;
  document.getElementById("fYear").value = patient.year;
  document.getElementById("fBlood").value = patient.blood;
  document.getElementById("fEmergencyContact").value = patient.emergencyContact || "";
  document.getElementById("fEmergencyContactNumber").value = patient.emergencyContactNumber || "";
  document.getElementById("fAllergies").value = patient.allergies || "";
  document.getElementById("fExistingConditions").value = patient.existingConditions || "";
  document.getElementById("registerModalTitle").textContent = "Edit Patient";
  document.getElementById("savePatientButton").textContent = "Save Changes";
  registerModal.classList.add("open");
  document.getElementById("fFirstName").focus();
}

function closeModal() {
  registerModal.classList.remove("open");
  registerForm.reset();
  editingPatientId = null;
  document.getElementById("fId").readOnly = false;
}

document.getElementById("registerBtn").addEventListener("click", openModal);
document.getElementById("closeModal").addEventListener("click", closeModal);
document.getElementById("cancelModal").addEventListener("click", closeModal);
registerModal.addEventListener("click", (e) => {
  if (e.target === registerModal) closeModal();
});

document.getElementById("patientTableBody").addEventListener("click", (event) => {
  const emailButton = event.target.closest("[data-patient-email]");
  if (emailButton) {
    const patient = patients.find((item) => item.id === emailButton.dataset.patientEmail);
    if (patient) openEmailNotification(patient);
    return;
  }
  const apptButton = event.target.closest("[data-patient-appt]");
  if (apptButton) {
    openAppointmentModal({ patientId: apptButton.dataset.patientAppt, type: "checkup" });
    return;
  }
  const notifyButton = event.target.closest("[data-patient-notify]");
  if (notifyButton) {
    openSendFollowupNotifModal({ patientId: notifyButton.dataset.patientNotify });
    return;
  }
  const editLink = event.target.closest("[data-patient-edit]");
  if (!editLink) return;
  event.preventDefault();
  const patient = patients.find((item) => item.id === editLink.dataset.patientEdit);
  if (patient) openPatientEdit(patient);
});

const emailNotificationModal = document.getElementById("emailNotificationModal");
const emailNotificationForm = document.getElementById("emailNotificationForm");
let notificationPatient = null;
let notificationFollowupReason = "";

function updateEmailTemplate() {
  if (!notificationPatient) return;
  const isFollowup = document.getElementById("emailNotificationType").value === "followup";
  const subject = document.getElementById("emailNotificationSubject");
  const body = document.getElementById("emailNotificationBody");
  subject.value = isFollowup ? "Follow-up checkup reminder" : "An update from the Trimex Colleges clinic";
  body.value = isFollowup
    ? [
        `Dear ${notificationPatient.name},`,
        "",
        `Our clinic would like to remind you to schedule a follow-up checkup${notificationFollowupReason ? ` regarding ${notificationFollowupReason}` : ""}. Please contact the clinic to arrange a convenient time.`,
        "",
        "Regards,",
        "Trimex Colleges Clinic",
      ].join("\n")
    : [
        `Dear ${notificationPatient.name},`,
        "",
        "We are contacting you with an update from the Trimex Colleges clinic.",
        "",
        "Regards,",
        "Trimex Colleges Clinic",
      ].join("\n");
}

function openEmailNotification(patient, reason = "") {
  notificationPatient = patient;
  notificationFollowupReason = reason;
  emailNotificationForm.reset();
  document.getElementById("emailRecipient").textContent = `To: ${patient.name} <${patient.email}>`;
  document.getElementById("emailNotificationFeedback").textContent = "";
  document.getElementById("emailNotificationType").value = reason ? "followup" : "update";
  updateEmailTemplate();
  document.getElementById("sendEmailNotification").disabled = false;
  document.getElementById("sendEmailNotification").textContent = "Send email";
  emailNotificationModal.classList.add("open");
  document.getElementById("emailNotificationSubject").focus();
}

function closeEmailNotification() {
  emailNotificationModal.classList.remove("open");
  emailNotificationForm.reset();
  notificationPatient = null;
  notificationFollowupReason = "";
}

document.getElementById("followupList").addEventListener("click", (event) => {
  const schedBtn = event.target.closest("[data-followup-schedule]");
  if (schedBtn) {
    openAppointmentModal({
      patientId: schedBtn.dataset.followupSchedule,
      visitId: schedBtn.dataset.followupVisit ? Number(schedBtn.dataset.followupVisit) : null,
      type: "followup",
      reason: `Follow-up check-up: ${schedBtn.dataset.followupReason || ""}`,
    });
    return;
  }
  const notifyBtn = event.target.closest("[data-followup-notify]");
  if (notifyBtn) {
    openSendFollowupNotifModal({
      patientId: notifyBtn.dataset.followupNotify,
      visitId: notifyBtn.dataset.followupVisit ? Number(notifyBtn.dataset.followupVisit) : null,
      appointmentId: notifyBtn.dataset.followupAppt ? Number(notifyBtn.dataset.followupAppt) : null,
      reason: notifyBtn.dataset.followupReason || "",
      dueDate: notifyBtn.dataset.followupDue || "",
    });
    return;
  }
  const emailBtn = event.target.closest("[data-followup-email]");
  if (emailBtn) {
    const patient = patients.find((item) => item.id === emailBtn.dataset.followupEmail);
    if (patient) openEmailNotification(patient, emailBtn.dataset.followupReason);
  }
});

document.getElementById("emailNotificationType").addEventListener("change", updateEmailTemplate);
document.getElementById("closeEmailNotification").addEventListener("click", closeEmailNotification);
document.getElementById("cancelEmailNotification").addEventListener("click", closeEmailNotification);
emailNotificationModal.addEventListener("click", (event) => {
  if (event.target === emailNotificationModal) closeEmailNotification();
});

emailNotificationForm.addEventListener("submit", async (event) => {
  event.preventDefault();
  if (!notificationPatient) return;
  const submitButton = document.getElementById("sendEmailNotification");
  const feedback = document.getElementById("emailNotificationFeedback");
  submitButton.disabled = true;
  feedback.className = "email-feedback";
  feedback.textContent = "Sending email...";
  try {
    await apiRequest({
      type: "email_notification",
      patientId: notificationPatient.id,
      subject: document.getElementById("emailNotificationSubject").value.trim(),
      message: document.getElementById("emailNotificationBody").value.trim(),
    });
    feedback.classList.add("success");
    feedback.textContent = "Email accepted for delivery.";
    submitButton.textContent = "Sent";
  } catch (error) {
    feedback.classList.add("error");
    feedback.textContent = error.message;
    submitButton.disabled = false;
  }
});

registerForm.addEventListener("submit", async (event) => {
  event.preventDefault();
  const firstName = document.getElementById("fFirstName").value.trim();
  const lastName = document.getElementById("fLastName").value.trim();
  const payload = {
    type: "patient",
    action: editingPatientId ? "update" : "create",
    id: editingPatientId || document.getElementById("fId").value.trim(),
    firstName,
    lastName,
    name: `${firstName} ${lastName}`.trim(),
    dateOfBirth: document.getElementById("fDateOfBirth").value,
    gender: document.getElementById("fGender").value,
    contactNumber: document.getElementById("fContactNumber").value.trim(),
    email: document.getElementById("fEmail").value.trim(),
    course: document.getElementById("fCourse").value.trim(),
    year: document.getElementById("fYear").value,
    blood: document.getElementById("fBlood").value,
    emergencyContact: document.getElementById("fEmergencyContact").value.trim(),
    emergencyContactNumber: document.getElementById("fEmergencyContactNumber").value.trim(),
    allergies: document.getElementById("fAllergies").value.trim(),
    existingConditions: document.getElementById("fExistingConditions").value.trim(),
  };
  try {
    await apiRequest(payload);
    await loadClinicData();
    closeModal();
  } catch (error) {
    alert(`Could not ${editingPatientId ? "update" : "save"} patient: ${error.message}`);
  }
});

/* ==================== Navigation & Auth Controls ==================== */
document.querySelectorAll(".nav-item").forEach((item) => {
  item.addEventListener("click", (e) => {
    e.preventDefault();
    switchPage(item.dataset.page);
  });
});

document.addEventListener("click", (event) => {
  const goLink = event.target.closest("[data-go-page]");
  if (!goLink) return;
  event.preventDefault();
  switchPage(goLink.dataset.goPage);
});

document.querySelector(".logout").addEventListener("click", async (event) => {
  event.preventDefault();
  try {
    await fetch("api.php", {
      method: "POST",
      headers: { "Content-Type": "application/json" },
      body: JSON.stringify({ type: "auth", action: "logout" }),
    });
  } finally {
    window.location.replace("login.html");
  }
});

const changePasswordModal = document.getElementById("changePasswordModal");
const changePasswordForm = document.getElementById("changePasswordForm");
const changePasswordFeedback = document.getElementById("changePasswordFeedback");
const saveAdminPassword = document.getElementById("saveAdminPassword");

function closeChangePasswordModal() {
  changePasswordModal.classList.remove("open");
  changePasswordForm.reset();
  changePasswordFeedback.textContent = "";
  changePasswordFeedback.className = "email-feedback";
  saveAdminPassword.disabled = false;
  saveAdminPassword.textContent = "Update password";
}

document.getElementById("openChangePassword").addEventListener("click", (event) => {
  event.preventDefault();
  closeChangePasswordModal();
  changePasswordModal.classList.add("open");
  document.getElementById("currentAdminPassword").focus();
});

document.getElementById("closeChangePassword").addEventListener("click", closeChangePasswordModal);
document.getElementById("cancelChangePassword").addEventListener("click", closeChangePasswordModal);
changePasswordModal.addEventListener("click", (event) => {
  if (event.target === changePasswordModal) closeChangePasswordModal();
});

changePasswordForm.addEventListener("submit", async (event) => {
  event.preventDefault();
  changePasswordFeedback.textContent = "";
  changePasswordFeedback.className = "email-feedback";
  saveAdminPassword.disabled = true;
  saveAdminPassword.textContent = "Updating...";
  try {
    await apiRequest({
      type: "auth",
      action: "change-password",
      currentPassword: document.getElementById("currentAdminPassword").value,
      password: document.getElementById("newAdminPassword").value,
      passwordConfirm: document.getElementById("confirmAdminPassword").value,
    });
    changePasswordForm.reset();
    changePasswordFeedback.textContent = "Password changed successfully.";
    changePasswordFeedback.classList.add("success");
    saveAdminPassword.textContent = "Updated";
  } catch (error) {
    changePasswordFeedback.textContent = error.message;
    changePasswordFeedback.classList.add("error");
    saveAdminPassword.disabled = false;
    saveAdminPassword.textContent = "Update password";
  }
});

async function initializeClinic() {
  document.getElementById("topBarDate").textContent = new Date().toLocaleDateString("en-US", {
    weekday: "long",
    year: "numeric",
    month: "long",
    day: "numeric",
  });

  try {
    const response = await fetch("api.php?action=auth-status", { cache: "no-store" });
    if (!response.ok) throw new Error("Could not verify the user session.");
    const auth = await response.json();
    if (!auth.authenticated || !auth.user) {
      window.location.replace("login.html");
      return;
    }
    applyRoleUI(auth.user);
    document.documentElement.classList.remove("auth-pending");
    await loadClinicData();
  } catch (error) {
    window.location.replace("login.html");
  }
}

initializeClinic();
