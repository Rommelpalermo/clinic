const authForm = document.getElementById("authForm");
const authMessage = document.getElementById("authMessage");
const authTitle = document.getElementById("authTitle");
const authDescription = document.getElementById("authDescription");
const authTabs = document.getElementById("authTabs");
const setupNameRow = document.getElementById("setupNameRow");
const studentIdRow = document.getElementById("studentIdRow");
const confirmPasswordRow = document.getElementById("confirmPasswordRow");
const authUsernameLabel = document.getElementById("authUsernameLabel");
const authFullName = document.getElementById("authFullName");
const authStudentId = document.getElementById("authStudentId");
const authUsername = document.getElementById("authUsername");
const authPassword = document.getElementById("authPassword");
const authPasswordConfirm = document.getElementById("authPasswordConfirm");
const authSubmit = document.getElementById("authSubmit");

let setupRequired = false;
let authMode = "login"; // 'setup' | 'login' | 'register'

function applyAuthMode(mode) {
  authMode = mode;
  authMessage.textContent = "";
  document.querySelectorAll(".auth-tab").forEach((tab) => {
    tab.classList.toggle("active", tab.dataset.authMode === mode);
  });

  if (mode === "setup") {
    authTabs.hidden = true;
    setupNameRow.hidden = false;
    studentIdRow.hidden = true;
    confirmPasswordRow.hidden = true;
    authStudentId.required = false;
    authPasswordConfirm.required = false;
    authTitle.textContent = "Create admin account";
    authDescription.textContent =
      "Create the first administrator account to secure this clinic. Use a password with at least 12 characters.";
    authUsernameLabel.textContent = "Admin username";
    authPassword.autocomplete = "new-password";
    authPassword.minLength = 12;
    authSubmit.textContent = "Create admin account";
    return;
  }

  authTabs.hidden = false;
  setupNameRow.hidden = true;

  if (mode === "register") {
    studentIdRow.hidden = false;
    confirmPasswordRow.hidden = false;
    authStudentId.required = true;
    authPasswordConfirm.required = true;
    authTitle.textContent = "Student / Patient sign up";
    authDescription.textContent =
      "Link your registered Student ID to book clinic appointments and receive follow-up check-up notifications.";
    authUsernameLabel.textContent = "Choose a username";
    authPassword.autocomplete = "new-password";
    authPassword.minLength = 8;
    authSubmit.textContent = "Create student account";
  } else {
    studentIdRow.hidden = true;
    confirmPasswordRow.hidden = true;
    authStudentId.required = false;
    authPasswordConfirm.required = false;
    authTitle.textContent = "Sign in";
    authDescription.textContent = "Sign in with your clinic admin, staff, or student account.";
    authUsernameLabel.textContent = "Username";
    authPassword.autocomplete = "current-password";
    authPassword.minLength = 0;
    authSubmit.textContent = "Sign in";
  }
}

document.querySelectorAll(".auth-tab").forEach((tab) => {
  tab.addEventListener("click", () => {
    if (!setupRequired) applyAuthMode(tab.dataset.authMode);
  });
});

async function initializeAuthPage() {
  try {
    const response = await fetch("api.php?action=auth-status", { cache: "no-store" });
    const status = await response.json();
    if (!response.ok) throw new Error(status.error || "Could not check clinic setup.");
    if (status.authenticated) {
      window.location.replace("index.html");
      return;
    }

    setupRequired = status.setupRequired;
    applyAuthMode(setupRequired ? "setup" : "login");
  } catch (error) {
    authMessage.textContent = error.message;
    authSubmit.disabled = true;
  }
}

authForm.addEventListener("submit", async (event) => {
  event.preventDefault();
  authMessage.textContent = "";

  const submitLabel = authSubmit.textContent;
  authSubmit.disabled = true;
  authSubmit.textContent =
    authMode === "setup"
      ? "Creating admin..."
      : authMode === "register"
        ? "Creating account..."
        : "Signing in...";

  const payload =
    authMode === "setup"
      ? {
          type: "auth",
          action: "setup",
          fullName: authFullName.value.trim(),
          username: authUsername.value.trim(),
          password: authPassword.value,
        }
      : authMode === "register"
        ? {
            type: "auth",
            action: "register-patient",
            patientId: authStudentId.value.trim(),
            username: authUsername.value.trim(),
            password: authPassword.value,
            passwordConfirm: authPasswordConfirm.value,
          }
        : {
            type: "auth",
            action: "login",
            username: authUsername.value.trim(),
            password: authPassword.value,
          };

  try {
    const response = await fetch("api.php", {
      method: "POST",
      headers: { "Content-Type": "application/json" },
      body: JSON.stringify(payload),
    });
    const result = await response.json();
    if (!response.ok) {
      if (authMode === "setup" && response.status === 409) {
        setupRequired = false;
        applyAuthMode("login");
        authMessage.textContent = result.error || "An admin account already exists. Sign in instead.";
        authSubmit.disabled = false;
        return;
      }
      throw new Error(result.error || "Authentication failed.");
    }
    window.location.replace("index.html");
  } catch (error) {
    authMessage.textContent = error.message;
    authSubmit.disabled = false;
    authSubmit.textContent = submitLabel;
  }
});

initializeAuthPage();
