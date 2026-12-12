/* =========================================================
   VALENCIA CITY PUBLIC MARKET
   JAVASCRIPT
========================================================= */


/* =========================================================
   PAGE DETECTION
========================================================= */

const currentPage =
  window.location.pathname
    .split("/")
    .pop()
    .toLowerCase();


/* =========================================================
   MESSAGE MODAL ELEMENTS
========================================================= */

const msgOverlay =
  document.getElementById("msgOverlay1");

const msgTitle =
  document.getElementById("msgTitle1");

const msgText =
  document.getElementById("msgText1");

const msgOkBtn =
  document.getElementById("msgOkBtn1");

const msgCancelBtn =
  document.getElementById("msgCancelBtn1");

const msgIcon =
  document.getElementById("msgIcon1");


/* =========================================================
   SHOW MESSAGE
========================================================= */

function showMessage(
  title,
  message,
  type = "warning",
  callback = null,
  showCancel = false
) {

  /* FALLBACK: a page without the message box. A question must stay answerable. */

  if (!msgOverlay) {

    if (showCancel) {

      if (window.confirm(message) && callback) {
        callback();
      }

      return;
    }

    alert(message);

    if (callback) {
      callback();
    }

    return;
  }


  /* TITLE */

  if (msgTitle) {

    msgTitle.textContent =
      title;

  }


  /* MESSAGE */

  if (msgText) {

    msgText.textContent =
      message;

  }


  /* ICON */

  if (msgIcon) {

    let iconPath =
      "Images/Icons/warning.png";

    let iconAlt =
      "Warning";


    if (type === "success") {

      iconPath =
        "Images/Icons/success.png";

      iconAlt =
        "Success";

    }

    else if (type === "error") {

      iconPath =
        "Images/Icons/error.png";

      iconAlt =
        "Error";

    }


    msgIcon.innerHTML = `
      <img
        src="${iconPath}"
        alt="${iconAlt}"
      >
    `;

  }


  /* SHOW MODAL */

  /* an inline display set elsewhere would hide the box for good */
  msgOverlay.style.display = "";

  msgOverlay.classList.add(
    "show"
  );

  msgOverlay.setAttribute(
    "aria-hidden",
    "false"
  );


  /* OK BUTTON */

  if (msgOkBtn) {

    msgOkBtn.onclick =
      function () {

        closeMessage();


        if (callback) {

          callback();

        }

      };

  }


  /* CANCEL BUTTON: only for questions the person may say no to */

  messageDismissible = showCancel;

  if (msgCancelBtn) {

    msgCancelBtn.style.display =
      showCancel ? "" : "none";

    msgCancelBtn.onclick =
      function () {

        closeMessage();

      };

  }

}


/* Escape or a click outside the box closes a question (Logout) without answering it. */

let messageDismissible = false;

document.addEventListener(
  "keydown",
  function (event) {

    if (
      event.key === "Escape" &&
      messageDismissible &&
      msgOverlay &&
      msgOverlay.classList.contains("show")
    ) {

      closeMessage();

    }

  }
);

if (msgOverlay) {

  msgOverlay.addEventListener(
    "click",
    function (event) {

      if (
        event.target === msgOverlay &&
        messageDismissible
      ) {

        closeMessage();

      }

    }
  );

}


/* =========================================================
   CLOSE MESSAGE
========================================================= */

function closeMessage() {

  if (!msgOverlay) {
    return;
  }


  msgOverlay.classList.remove(
    "show"
  );


  msgOverlay.setAttribute(
    "aria-hidden",
    "true"
  );

}


/* =========================================================
   LOGIN FORM
========================================================= */

const loginForm =
  document.getElementById(
    "loginForm"
  );


if (loginForm) {

  loginForm.addEventListener(
    "submit",
    async function (event) {

      event.preventDefault();


      /* INPUTS */

      const usernameElement =
        document.getElementById(
          "username"
        );

      const passwordElement =
        document.getElementById(
          "password"
        );


      const username =
        usernameElement
          ? usernameElement.value
              .trim()
              .toLowerCase()
          : "";


      const password =
        passwordElement
          ? passwordElement.value
          : "";


      /* EMPTY BOTH */

      if (
        !username &&
        !password
      ) {

        showMessage(
          "Login Required",
          "Please enter your username and password.",
          "warning"
        );

        return;
      }


      /* EMPTY USERNAME */

      if (!username) {

        showMessage(
          "Username Required",
          "Please enter your username.",
          "warning"
        );

        return;
      }


      /* EMPTY PASSWORD */

      if (!password) {

        showMessage(
          "Password Required",
          "Please enter your password.",
          "warning"
        );

        return;
      }


      /* FIND ACCOUNT (built-in demo accounts and saved users) */

      if (!window.ValcityAPI) {

        showMessage(
          "Login Unavailable",
          "The sign-in file did not load. Check that shared/valcity_api.js is in the project.",
          "error"
        );

        return;
      }


      const loginResult =
        await ValcityAPI.login(
          username,
          password
        );


      /* LOGIN REFUSED */

      if (!loginResult.ok) {

        showMessage(
          loginResult.code === "pending"
            ? "Account Pending"
            : "Login Failed",
          loginResult.message,
          loginResult.code === "credentials"
            ? "error"
            : "warning"
        );

        return;
      }


      const account =
        loginResult.account;


      /* SAVE SESSION */

      sessionStorage.setItem(
        "isLoggedIn",
        "true"
      );

      sessionStorage.setItem(
        "userRole",
        account.role
      );

      sessionStorage.setItem(
        "username",
        account.username
      );

      sessionStorage.setItem(
        "fullName",
        account.name
      );

      sessionStorage.setItem(
        "userId",
        account.userId
      );

      sessionStorage.setItem(
        "tenantId",
        account.tenantId
      );


      /* SUCCESS */

      showMessage(
        "Login Successful",
        `Welcome, ${account.name}.`,
        "success",
        function () {

          window.location.href =
            account.redirect;

        }
      );

    }
  );

}


/* =========================================================
   REGISTRATION LIVES IN THE RENTER PORTAL
   This page has no sign-up logic of its own, so the form
   sends people to the page that does.
========================================================= */

const portalRegisterForm =
  document.getElementById("registerForm");

if (portalRegisterForm) {

  portalRegisterForm.addEventListener(
    "submit",
    function (event) {

      event.preventDefault();

      showMessage(
        "Create your account in the Renter Portal",
        "Staff and renter accounts are created on the Renter Portal sign-up page. The market office approves each new account before it can sign in.",
        "warning",
        function () {

          window.location.href =
            "../Renter Portal/index.html";

        }
      );

    }
  );

}


/* =========================================================
   PASSWORD TOGGLE
========================================================= */

function togglePass(
  inputId,
  iconId
) {

  const input =
    document.getElementById(
      inputId
    );

  const icon =
    document.getElementById(
      iconId
    );


  if (!input) {
    return;
  }


  /* SHOW */

  if (
    input.type ===
    "password"
  ) {

    input.type =
      "text";


    if (icon) {

      icon.src =
        "Images/Icons/hide.png";

      icon.alt =
        "Hide Password";

    }

  }


  /* HIDE */

  else {

    input.type =
      "password";


    if (icon) {

      icon.src =
        "Images/Icons/show.png";

      icon.alt =
        "Show Password";

    }

  }

}


/* =========================================================
   LOGIN PASSWORD TOGGLE
========================================================= */

const togglePassword =
  document.getElementById(
    "togglePassword"
  );

const passwordInput =
  document.getElementById(
    "password"
  );


if (
  togglePassword &&
  passwordInput
) {

  togglePassword.addEventListener(
    "click",
    function () {

      togglePass(
        "password",
        "toggleIcon"
      );

    }
  );

}


/* =========================================================
   PORTAL PROTECTION
========================================================= */

function protectPortal(
  requiredRole
) {

  /*
     No check of the saved sessionStorage copy here: a page opened in a
     new tab has none, yet the person is still signed in. The server
     decides. The page stays hidden until it answers, then a wrong role
     or an expired session goes to the login page.
  */
  if (window.ValcityAPI) {
    ValcityAPI.requireRole(requiredRole);
    return true;
  }

  window.location.href =
    "index.html";

  return false;

}


/* =========================================================
   ADMIN PORTAL
========================================================= */

/*
   Every admin page needs an admin sign-in, not just the dashboard.
   Without this a renter or staff member could open
   admin_tenant_management.html directly and change records.
*/

if (
  currentPage.indexOf("admin_") === 0
) {

  protectPortal(
    "admin"
  );

}


/* =========================================================
   RENTER PORTAL
========================================================= */

if (
  currentPage ===
  "renter_dashboard.html"
) {

  protectPortal(
    "renter"
  );

}


/* =========================================================
   STAFF PORTAL
========================================================= */

if (
  currentPage ===
  "staff_dashboard.html"
) {

  protectPortal(
    "staff"
  );

}


/* =========================================================
   LOGIN / REGISTER CARD SWITCHING
========================================================= */

const loginCard =
  document.getElementById("loginCard");

const registerCard =
  document.getElementById("registerCard");

const goToRegister =
  document.getElementById("goToRegister");

const goToLogin =
  document.getElementById("goToLogin");


/* =========================================================
   SHOW REGISTER
========================================================= */

if (
  goToRegister &&
  loginCard &&
  registerCard
) {

  goToRegister.addEventListener(
    "click",
    function () {

      loginCard.classList.add("hidden");

      registerCard.classList.remove("hidden");

      window.scrollTo({
        top: 0,
        behavior: "smooth"
      });

    }
  );

}


/* =========================================================
   BACK TO LOGIN
========================================================= */

if (
  goToLogin &&
  loginCard &&
  registerCard
) {

  goToLogin.addEventListener(
    "click",
    function () {

      registerCard.classList.add("hidden");

      loginCard.classList.remove("hidden");

      window.scrollTo({
        top: 0,
        behavior: "smooth"
      });

    }
  );

}


/* =========================================================
   DISPLAY LOGGED-IN USER
========================================================= */

const userNameElement =
  document.getElementById(
    "userName"
  );


if (userNameElement) {

  const savedName =
    sessionStorage.getItem(
      "fullName"
    );

  const savedUsername =
    sessionStorage.getItem(
      "username"
    );


  if (savedName) {

    userNameElement.textContent =
      savedName;

  }

  else if (savedUsername) {

    userNameElement.textContent =
      savedUsername;

  }

}


/* =========================================================
   DATE AND TIME
========================================================= */

function updateDateTime() {

  const dateTime =
    document.getElementById(
      "dateTime"
    );


  if (!dateTime) {
    return;
  }


  const now =
    new Date();


  const options = {

    weekday: "long",

    year: "numeric",

    month: "long",

    day: "numeric",

    hour: "2-digit",

    minute: "2-digit",

    second: "2-digit"

  };


  dateTime.textContent =
    now.toLocaleString(
      "en-PH",
      options
    );

}


/* INITIAL */

updateDateTime();


/* LIVE */

setInterval(
  updateDateTime,
  1000
);


/* =========================================================
   SIDEBAR ELEMENTS
========================================================= */

const hamburgerBtn =
  document.getElementById(
    "hamburgerBtn"
  );

const sidebar =
  document.getElementById(
    "sidebar"
  );

const sidebarClose =
  document.getElementById(
    "sidebarClose"
  );

const sidebarOverlay =
  document.getElementById(
    "sidebarOverlay"
  );


/* =========================================================
   SIDEBAR BREAKPOINT
========================================================= */

const SIDEBAR_BREAKPOINT =
  900;


/* =========================================================
   CHECK SMALL SCREEN
========================================================= */

function isSmallScreen() {

  return (
    window.innerWidth <=
    SIDEBAR_BREAKPOINT
  );

}


/* =========================================================
   UPDATE HAMBURGER ARIA
========================================================= */

function updateHamburgerState() {

  if (
    !hamburgerBtn ||
    !sidebar
  ) {

    return;

  }


  const isOpen =
    !sidebar.classList.contains(
      "closed"
    );


  hamburgerBtn.setAttribute(
    "aria-expanded",
    String(isOpen)
  );


  hamburgerBtn.setAttribute(
    "aria-label",
    isOpen
      ? "Close Menu"
      : "Open Menu"
  );

}


/* =========================================================
   CLOSE SIDEBAR
========================================================= */

function closeSidebar() {

  if (!sidebar) {
    return;
  }


  /*
     Only actually close it
     on minimized/small screen.
  */

  if (isSmallScreen()) {

    sidebar.classList.add(
      "closed"
    );

  }


  /*
     Overlay is NEVER used.
  */

  if (sidebarOverlay) {

    sidebarOverlay.classList.remove(
      "show"
    );

  }


  updateHamburgerState();

}


/* =========================================================
   OPEN SIDEBAR
========================================================= */

function openSidebar() {

  if (!sidebar) {
    return;
  }


  /*
     Only open through hamburger
     on minimized/small screen.
  */

  if (isSmallScreen()) {

    sidebar.classList.remove(
      "closed"
    );

  }


  /*
     Overlay is NEVER used.
  */

  if (sidebarOverlay) {

    sidebarOverlay.classList.remove(
      "show"
    );

  }


  updateHamburgerState();

}


/* =========================================================
   INITIALIZE SIDEBAR
========================================================= */

function initializeSidebar() {

  if (!sidebar) {
    return;
  }


  /*
     DESKTOP
     Sidebar OPEN
  */

  if (!isSmallScreen()) {

    sidebar.classList.remove(
      "closed"
    );

  }


  /*
     MINIMIZED
     Sidebar CLOSED
  */

  else {

    sidebar.classList.add(
      "closed"
    );

  }


  /*
     Overlay disabled.
  */

  if (sidebarOverlay) {

    sidebarOverlay.classList.remove(
      "show"
    );

  }


  updateHamburgerState();

}


/* =========================================================
   INITIALIZE
========================================================= */

initializeSidebar();


/* =========================================================
   HAMBURGER CLICK
========================================================= */

if (
  hamburgerBtn &&
  sidebar
) {

  hamburgerBtn.addEventListener(
    "click",
    function (event) {

      event.preventDefault();

      event.stopPropagation();


      /*
         Only work when minimized.
      */

      if (!isSmallScreen()) {

        return;

      }


      /*
         CLOSED -> OPEN
      */

      if (
        sidebar.classList.contains(
          "closed"
        )
      ) {

        openSidebar();

      }


      /*
         OPEN -> CLOSED
      */

      else {

        closeSidebar();

      }

    }
  );

}


/* =========================================================
   CLOSE BUTTON CLICK
========================================================= */

if (
  sidebarClose &&
  sidebar
) {

  sidebarClose.addEventListener(
    "click",
    function (event) {

      event.preventDefault();

      event.stopPropagation();


      closeSidebar();

    }
  );

}


/* =========================================================
   OVERLAY DISABLED
========================================================= */

if (sidebarOverlay) {

  sidebarOverlay.classList.remove(
    "show"
  );


  sidebarOverlay.style.display =
    "none";

  sidebarOverlay.style.pointerEvents =
    "none";

}


/* =========================================================
   WINDOW RESIZE
========================================================= */

window.addEventListener(
  "resize",
  function () {

    if (!sidebar) {
      return;
    }


    /*
       DESKTOP
       Automatically keep sidebar open.
    */

    if (!isSmallScreen()) {

      sidebar.classList.remove(
        "closed"
      );

    }


    /*
       MINIMIZED
       Automatically close only when
       crossing from desktop into small.
    */

    else {

      /*
         Do NOT force-open sidebar.
         Hamburger remains available.
      */

      /*
         If the page is resized to small,
         keep it closed initially.
      */

      if (
        !hamburgerBtn ||
        !hamburgerBtn
          .dataset
          .userInteracted
      ) {

        sidebar.classList.add(
          "closed"
        );

      }

    }


    updateHamburgerState();

  }
);


/* =========================================================
   MARK HAMBURGER AS USED
========================================================= */

if (hamburgerBtn) {

  hamburgerBtn.addEventListener(
    "click",
    function () {

      hamburgerBtn.dataset.userInteracted =
        "true";

    },
    {
      once: false,
      capture: true
    }
  );

}


/* =========================================================
   SIDEBAR ACTIVE NAVIGATION
========================================================= */

const navItems =
  document.querySelectorAll(
    ".nav-item"
  );


navItems.forEach(
  function (item) {

    item.addEventListener(
      "click",
      function () {

        navItems.forEach(
          function (nav) {

            nav.classList.remove(
              "active"
            );

          }
        );


        item.classList.add(
          "active"
        );

      }
    );

  }
);


/* =========================================================
   LOGOUT
========================================================= */

const logoutBtn =
  document.getElementById(
    "logoutBtn"
  );


if (logoutBtn) {

  logoutBtn.addEventListener(
    "click",
    function (event) {

      event.preventDefault();


      showMessage(
        "Logout",
        "Are you sure you want to logout?",
        "warning",
        function () {

          if (window.ValcityAPI) {
            ValcityAPI.signOut("index.html");
          } else {
            sessionStorage.clear();
            window.location.href = "index.html";
          }

        },
        true
      );

    }
  );

}


/* =========================================================
   STALL MANAGEMENT
   VALENCIA CITY PUBLIC MARKET
   Stalls live in the MySQL database and are read and changed
   through the PHP API. The server makes the stall number.
========================================================= */

(function initializeStallManagement() {
  "use strict";

  /* =======================================================
     PAGE ELEMENTS
  ======================================================= */

  const stallTableBody = document.getElementById("stallTableBody");
  const stallForm = document.getElementById("stallForm");
  const stallModalOverlay = document.getElementById("stallModalOverlay");
  const stallModalTitle = document.getElementById("stallModalTitle");
  const stallModalClose = document.getElementById("stallModalClose");
  const stallModalCancel = document.getElementById("stallModalCancel");
  const addStallBtn = document.getElementById("addStallBtn");

  const sectionSelect = document.getElementById("section");
  const stallDisplay = document.getElementById("stallDisplay");
  const stallNumberInput = document.getElementById("stallNumber");
  const rentalRateInput = document.getElementById("rentalRate");
  const locationInput = document.getElementById("stallLocation");

  // The owner's words for a stall's status; the database keeps Vacant / Maintenance.
  function stallStatusLabel(status) {
    return status === "Vacant" ? "Available" : status === "Maintenance" ? "Under Maintenance" : status;
  }
  const tenantNameInput = document.getElementById("tenantName");
  const tenantField = document.getElementById("tenantField");
  const statusField = document.getElementById("statusField");
  const statusSelect = document.getElementById("status");
  const saveButton = stallForm ? stallForm.querySelector(".stall-btn-save") : null;

  const sectionTabs = document.getElementById("sectionTabs");
  const statusFilter = document.getElementById("statusFilter");
  const searchInput = document.getElementById("searchInput");
  const entriesText = document.getElementById("entriesText");

  // Stop if this page does not contain the stall management table.
  if (!stallTableBody || !stallForm || !stallModalOverlay) {
    return;
  }

  const api = window.ValcityAPI;

  /* =======================================================
     CONFIGURATION
  ======================================================= */

  const STALL_SECTIONS = ["Meat", "Fish", "Vegetables", "Rice", "Wholesale"];

  let stalls = [];
  let loaded = false;
  let loadError = "";
  let saving = false;
  let activeSection = "all";
  let editingStallId = null;

  /* =======================================================
     MESSAGE HELPERS
  ======================================================= */

  function showStallMessage(title, message, type, onConfirm) {
    const overlay = document.getElementById("msgOverlay");
    const titleElement = document.getElementById("msgTitle");
    const textElement = document.getElementById("msgText");
    const iconElement = document.getElementById("msgIcon");
    const okButton = document.getElementById("msgOkBtn");
    const cancelButton = document.getElementById("msgCancelBtn");

    if (!overlay || !titleElement || !textElement || !okButton) {
      window.alert(title + "\n\n" + message);
      return;
    }

    titleElement.textContent = title;
    textElement.textContent = message;

    if (iconElement) {
      const iconNames = { success: "success.png", error: "error.png", warning: "warning.png" };
      iconElement.replaceChildren();

      const img = document.createElement("img");
      img.src = "Images/Icons/" + (iconNames[type] || "warning.png");
      img.alt = type || "Message";
      iconElement.appendChild(img);
    }

    function close() {
      overlay.classList.remove("show");
      overlay.setAttribute("aria-hidden", "true");
    }

    // With a confirm callback the box asks; otherwise it only informs.
    if (cancelButton) {
      cancelButton.style.display = onConfirm ? "" : "none";
      cancelButton.onclick = close;
    }

    okButton.textContent = onConfirm ? "Delete" : "OK";
    okButton.onclick = function () {
      close();
      if (onConfirm) onConfirm();
    };

    overlay.classList.add("show");
    overlay.setAttribute("aria-hidden", "false");
  }

  /* =======================================================
     LOAD FROM THE SERVER
  ======================================================= */

  async function loadStalls() {
    if (!api) {
      loadError = "The API file did not load. Check that shared/valcity_api.js is in the project.";
      renderStalls();
      return;
    }

    const result = await api.stalls.list();

    if (result.ok) {
      stalls = result.data;
      loaded = true;
      loadError = "";
    } else if (result.status === 401 || result.status === 403) {
      window.location.replace("index.html");
      return;
    } else {
      loadError = result.message || "The stalls could not be loaded.";
    }

    renderStalls();
  }

  function findStall(id) {
    return stalls.find(function (stall) {
      return String(stall.id) === String(id);
    }) || null;
  }

  /* =======================================================
     SECTION DROPDOWN
  ======================================================= */

  function populateSections() {
    if (!sectionSelect) {
      return;
    }

    sectionSelect.replaceChildren();

    const placeholder = document.createElement("option");
    placeholder.value = "";
    placeholder.textContent = "Select Section";
    sectionSelect.appendChild(placeholder);

    STALL_SECTIONS.forEach(function (section) {
      const option = document.createElement("option");
      option.value = section;
      option.textContent = section;
      sectionSelect.appendChild(option);
    });
  }

  populateSections();

  // The status list: a stall cannot be set Occupied here; that is done by assigning a tenant.
  if (statusSelect) {
    statusSelect.replaceChildren();

    ["Vacant", "Occupied", "Maintenance"].forEach(function (name) {
      const option = document.createElement("option");
      option.value = name;
      option.textContent = stallStatusLabel(name);
      statusSelect.appendChild(option);
    });
  }

  /* =======================================================
     STALL NUMBER PREVIEW
     The server decides the real number when the stall is saved.
  ======================================================= */

  let previewToken = 0;

  async function updateStallNumber() {
    if (!sectionSelect || !stallNumberInput || !stallDisplay) {
      return;
    }

    const section = sectionSelect.value;
    const token = ++previewToken;

    if (!section) {
      stallNumberInput.value = "";
      stallDisplay.value = "";
      return;
    }

    // Keep the current number while editing, unless the section changes.
    const existing = editingStallId ? findStall(editingStallId) : null;

    if (existing && existing.section === section) {
      stallNumberInput.value = existing.stallNo;
      stallDisplay.value = existing.stallNo;
      return;
    }

    stallDisplay.value = "…";

    const result = api ? await api.stalls.nextNumber(section) : { ok: false };

    if (token !== previewToken) {
      return;
    }

    const number = result.ok ? result.data.stallNo : "";

    stallNumberInput.value = number;
    stallDisplay.value = number || "Unavailable";
  }

  if (sectionSelect) {
    sectionSelect.addEventListener("change", updateStallNumber);
  }

  /* =======================================================
     FORMAT CURRENCY
  ======================================================= */

  function formatCurrency(amount) {
    return new Intl.NumberFormat("en-PH", {
      style: "currency",
      currency: "PHP",
      minimumFractionDigits: 2
    }).format(Number(amount) || 0);
  }

  /* =======================================================
     OPEN / CLOSE STALL MODAL
  ======================================================= */

  function openStallModal() {
    stallModalOverlay.style.display = "";
    stallModalOverlay.classList.add("show");
    stallModalOverlay.setAttribute("aria-hidden", "false");
  }

  function resetStallForm() {
    stallForm.reset();
    editingStallId = null;

    if (stallModalTitle) stallModalTitle.textContent = "Add Stall";
    if (sectionSelect) sectionSelect.disabled = false;
    if (tenantField) tenantField.style.display = "none";
    if (statusField) statusField.style.display = "none";
    if (statusSelect) statusSelect.disabled = false;

    updateStallNumber();
  }

  function closeStallModal() {
    stallModalOverlay.classList.remove("show");
    stallModalOverlay.setAttribute("aria-hidden", "true");
    resetStallForm();
  }

  if (addStallBtn) {
    addStallBtn.addEventListener("click", function () {
      resetStallForm();
      openStallModal();
    });
  }

  if (stallModalClose) stallModalClose.addEventListener("click", closeStallModal);
  if (stallModalCancel) stallModalCancel.addEventListener("click", closeStallModal);

  stallModalOverlay.addEventListener("click", function (event) {
    if (event.target === stallModalOverlay) {
      closeStallModal();
    }
  });

  document.addEventListener("keydown", function (event) {
    if (event.key === "Escape" && stallModalOverlay.classList.contains("show")) {
      closeStallModal();
    }
  });

  /* =======================================================
     RENDER STALL TABLE
  ======================================================= */

  function messageRow(text) {
    const row = document.createElement("tr");
    const cell = document.createElement("td");

    cell.colSpan = 6;
    cell.textContent = text;
    cell.style.textAlign = "center";
    cell.style.padding = "24px";

    row.appendChild(cell);
    return row;
  }

  function renderStalls() {
    if (!loaded) {
      stallTableBody.replaceChildren(messageRow(loadError || "Loading stalls..."));
      if (entriesText) entriesText.textContent = "";
      return;
    }

    const query = searchInput ? searchInput.value.trim().toLowerCase() : "";
    const selectedStatus = statusFilter ? statusFilter.value.toLowerCase() : "all";

    const filteredStalls = stalls.filter(function (stall) {
      const matchesSection =
        activeSection === "all" || stall.section.toLowerCase() === activeSection;

      const matchesStatus =
        selectedStatus === "all" || stall.status.toLowerCase() === selectedStatus;

      const matchesSearch =
        stall.stallNo.toLowerCase().includes(query) ||
        stall.section.toLowerCase().includes(query) ||
        String(stall.location || "").toLowerCase().includes(query) ||
        String(stall.tenantName || "").toLowerCase().includes(query);

      return matchesSection && matchesStatus && matchesSearch;
    });

    stallTableBody.replaceChildren();

    if (filteredStalls.length === 0) {
      stallTableBody.appendChild(messageRow("No stall records found."));
    } else {
      filteredStalls.forEach(function (stall) {
        const row = document.createElement("tr");

        const numberCell = document.createElement("td");
        numberCell.textContent = stall.stallNo;

        const sectionCell = document.createElement("td");
        sectionCell.textContent = stall.section;

        const locationCell = document.createElement("td");
        locationCell.textContent = stall.location || "—";

        const statusCell = document.createElement("td");
        const statusBadge = document.createElement("span");
        statusBadge.textContent = stallStatusLabel(stall.status);
        statusBadge.className = "stall-status " + stall.status.toLowerCase();
        statusCell.appendChild(statusBadge);

        const rentCell = document.createElement("td");
        rentCell.textContent = formatCurrency(stall.monthlyRate);

        const actionsCell = document.createElement("td");
        actionsCell.className = "stall-actions";

        const editButton = document.createElement("button");
        editButton.type = "button";
        editButton.textContent = "Edit";
        editButton.className = "stall-action-btn stall-edit-btn";
        editButton.setAttribute("aria-label", "Edit " + stall.stallNo);
        editButton.addEventListener("click", function () {
          editStall(stall.id);
        });

        const deleteButton = document.createElement("button");
        deleteButton.type = "button";
        deleteButton.textContent = "Delete";
        deleteButton.className = "stall-action-btn stall-delete-btn";
        deleteButton.setAttribute("aria-label", "Delete " + stall.stallNo);
        deleteButton.addEventListener("click", function () {
          deleteStall(stall.id);
        });

        actionsCell.appendChild(editButton);
        actionsCell.appendChild(deleteButton);

        row.appendChild(numberCell);
        row.appendChild(sectionCell);
        row.appendChild(locationCell);
        row.appendChild(statusCell);
        row.appendChild(rentCell);
        row.appendChild(actionsCell);

        stallTableBody.appendChild(row);
      });
    }

    if (entriesText) {
      entriesText.textContent =
        "Showing " + filteredStalls.length + " of " + stalls.length + " entries";
    }
  }

  /* =======================================================
     SECTION TABS, STATUS FILTER AND SEARCH
  ======================================================= */

  if (sectionTabs) {
    sectionTabs.addEventListener("click", function (event) {
      const button = event.target.closest("[data-section]");

      if (!button || !sectionTabs.contains(button)) {
        return;
      }

      activeSection = button.dataset.section.toLowerCase();

      sectionTabs.querySelectorAll(".sm-tab").forEach(function (tab) {
        tab.classList.toggle("active", tab === button);
      });

      renderStalls();
    });
  }

  if (statusFilter) statusFilter.addEventListener("change", renderStalls);
  if (searchInput) searchInput.addEventListener("input", renderStalls);

  /* =======================================================
     ADD / EDIT STALL
  ======================================================= */

  stallForm.addEventListener("submit", async function (event) {
    event.preventDefault();

    if (!api || saving) {
      return;
    }

    const section = sectionSelect ? sectionSelect.value : "";
    const rateText = rentalRateInput ? rentalRateInput.value.trim() : "";
    const rentalRate = Number(rateText);

    if (!STALL_SECTIONS.includes(section)) {
      showStallMessage("Section Required", "Please select a valid stall section.", "warning");
      return;
    }

    if (rateText === "" || !Number.isFinite(rentalRate) || rentalRate <= 0) {
      showStallMessage("Invalid Rental Rate", "Please enter a monthly rental rate greater than 0.", "warning");
      return;
    }

    const editing = editingStallId !== null;
    const data = {
      section: section,
      monthlyRate: rentalRate,
      location: locationInput ? locationInput.value.trim() : ""
    };

    if (editing && statusSelect && !statusSelect.disabled) {
      data.status = statusSelect.value;
    }

    saving = true;
    if (saveButton) saveButton.disabled = true;

    const result = editing
      ? await api.stalls.update(editingStallId, data)
      : await api.stalls.create(data);

    saving = false;
    if (saveButton) saveButton.disabled = false;

    if (!result.ok) {
      showStallMessage(editing ? "Stall Not Updated" : "Stall Not Added", result.message, "warning");

      if (result.status === 404) {
        closeStallModal();
        loadStalls();
      }
      return;
    }

    const saved = result.data;

    closeStallModal();
    await loadStalls();

    showStallMessage(
      editing ? "Update Successful" : "Stall Added",
      editing
        ? "Stall " + saved.stallNo + " has been updated."
        : "Stall " + saved.stallNo + " has been added successfully.",
      "success"
    );
  });

  /* =======================================================
     EDIT STALL
  ======================================================= */

  function editStall(id) {
    const stall = findStall(id);

    if (!stall) {
      showStallMessage("Stall Not Found", "The selected stall could not be found.", "error");
      return;
    }

    resetStallForm();
    editingStallId = stall.id;

    if (stallModalTitle) stallModalTitle.textContent = "Edit Stall";
    if (sectionSelect) sectionSelect.value = stall.section;
    if (stallNumberInput) stallNumberInput.value = stall.stallNo;
    if (stallDisplay) stallDisplay.value = stall.stallNo;
    if (rentalRateInput) rentalRateInput.value = stall.monthlyRate;
    if (locationInput) locationInput.value = stall.location || "";
    if (tenantField) tenantField.style.display = "block";
    if (statusField) statusField.style.display = "block";
    if (tenantNameInput) tenantNameInput.value = stall.tenantName || "";

    if (statusSelect) {
      statusSelect.value = stall.status;
      // An occupied stall is changed by removing its tenant, not by this list.
      statusSelect.disabled = stall.status === "Occupied";

      Array.from(statusSelect.options).forEach(function (option) {
        option.disabled = option.value === "Occupied" && stall.status !== "Occupied";
      });
    }

    openStallModal();
  }

  /* =======================================================
     DELETE STALL
  ======================================================= */

  function deleteStall(id) {
    const stall = findStall(id);

    if (!stall || !api) {
      return;
    }

    showStallMessage(
      "Delete Stall",
      "Delete stall " + stall.stallNo + "? This cannot be undone.",
      "warning",
      async function () {
        const result = await api.stalls.remove(stall.id);

        if (!result.ok) {
          showStallMessage("Stall Not Deleted", result.message, "warning");
          if (result.status === 404) loadStalls();
          return;
        }

        await loadStalls();
        showStallMessage("Stall Deleted", "Stall " + stall.stallNo + " has been deleted.", "success");
      }
    );
  }

  /* =======================================================
     INITIALIZE TABLE
  ======================================================= */

  renderStalls();
  loadStalls();

  // Pick up changes made on another device when the tab comes back into view.
  document.addEventListener("visibilitychange", function () {
    if (!document.hidden && !saving) loadStalls();
  });

})();



/* ==========================================
   TENANT MANAGEMENT JAVASCRIPT
   Tenants and stalls come from the MySQL database
   through the PHP API. A tenant is created together
   with a renter account (Users Management).
   ========================================== */

(function initializeTenantManagement() {
    const tenantTableBody = document.getElementById("tenantTableBody");
    const assignModal = document.getElementById("assignModal");
    const tenantListBody = document.getElementById("tenantListBody");
    const vacantStallTableBody = document.getElementById("stallTableBody");

    // Run only on the Tenant Management page
    if (!tenantTableBody || !assignModal) return;

    const api = window.ValcityAPI;

    const searchInput = document.getElementById("tmSearchInput");
    const sectionFilter = document.getElementById("tmSectionFilter");
    const entriesText = document.getElementById("tmEntriesText");

    const tenantSearch = document.getElementById("tenantSearch");
    const stallSearch = document.getElementById("stallSearch");

    let tenants = [];          // every tenant, with stall and balance figures
    let freeTenants = [];      // active tenants without a stall (assign modal)
    let vacantStalls = [];     // vacant stalls (assign modal)
    let loaded = false;
    let loadError = "";
    let selectedTenant = null;
    let busy = false;

    function escapeHTML(value) {
        return String(value ?? "").replace(/[&<>"']/g, function (char) {
            return {
                "&": "&amp;",
                "<": "&lt;",
                ">": "&gt;",
                '"': "&quot;",
                "'": "&#39;"
            }[char];
        });
    }

    function peso(value) {
        return new Intl.NumberFormat("en-PH", {
            style: "currency",
            currency: "PHP",
            minimumFractionDigits: 2
        }).format(Number(value) || 0);
    }

    /* ---------- message box (one box, with an optional Yes/No) ---------- */

    function showTenantMessage(title, message, type = "info", onConfirm = null, confirmLabel = "OK") {
        const overlay = document.getElementById("msgOverlay1");
        const titleElement = document.getElementById("msgTitle1");
        const textElement = document.getElementById("msgText1");
        const iconElement = document.getElementById("msgIcon1");
        const okButton = document.getElementById("msgOkBtn1");
        const cancelButton = document.getElementById("msgCancelBtn1");

        if (!overlay || !titleElement || !textElement) {
            window.alert(title + "\n\n" + message);
            return;
        }

        titleElement.textContent = title;
        textElement.textContent = message;

        if (iconElement) {
            iconElement.textContent =
                type === "success" ? "✓" :
                type === "error" ? "✕" : "i";
        }

        if (cancelButton) {
            cancelButton.style.display = onConfirm ? "" : "none";
            cancelButton.onclick = closeTenantMessage;
        }

        if (okButton) {
            okButton.textContent = onConfirm ? confirmLabel : "OK";
            okButton.onclick = function () {
                closeTenantMessage();
                if (onConfirm) onConfirm();
            };
        }

        overlay.classList.add("show");
        overlay.style.display = "flex";
    }

    function closeTenantMessage() {
        const overlay = document.getElementById("msgOverlay1");
        if (overlay) {
            overlay.classList.remove("show");
            overlay.style.display = "none";
        }
    }

    /* ---------- loading ---------- */

    async function loadTenants() {
        if (!api) {
            loadError = "The API file did not load. Check that shared/valcity_api.js is in the project.";
            renderTenantTable();
            return;
        }

        const result = await api.tenants.list();

        if (result.ok) {
            tenants = result.data;
            loaded = true;
            loadError = "";
        } else if (result.status === 401 || result.status === 403) {
            window.location.replace("index.html");
            return;
        } else {
            loadError = result.message || "The tenants could not be loaded.";
        }

        renderTenantTable();
    }

    async function loadAssignLists() {
        if (!api) return;

        const [free, vacant] = await Promise.all([
            api.tenants.list({ unassigned: 1 }),
            api.stalls.list({ status: "Vacant" })
        ]);

        freeTenants = free.ok ? free.data : [];
        vacantStalls = vacant.ok ? vacant.data : [];

        renderTenantChoices();
        renderVacantStalls();
    }

    /* ---------- tenant table ---------- */

    function tenantStatus(tenant) {
        if (tenant.status === "Inactive") return "Inactive";
        return tenant.stallNo ? "Occupied" : "Not assigned";
    }

    function balanceCell(tenant) {
        if (tenant.owed > 0) {
            return `${escapeHTML(peso(tenant.owed))}${
                tenant.overdueCount > 0
                    ? ' <span class="bill-badge overdue tm-mini-badge">Overdue</span>'
                    : ""
            }`;
        }

        return tenant.billCount > 0
            ? '<span class="tm-muted">Paid up</span>'
            : '<span class="tm-muted">No bills yet</span>';
    }

    function renderTenantTable() {
        if (!loaded) {
            tenantTableBody.innerHTML = `
                <tr>
                    <td colspan="7" style="text-align:center;padding:24px;">
                        ${escapeHTML(loadError || "Loading tenants...")}
                    </td>
                </tr>`;
            if (entriesText) entriesText.textContent = "";
            return;
        }

        const query = (searchInput?.value || "").trim().toLowerCase();
        const section = (sectionFilter?.value || "all").toLowerCase();

        const filtered = tenants.filter(tenant => {
            const matchesSearch = [
                tenant.fullName,
                tenant.stallNo,
                tenant.section,
                tenant.mobile,
                tenant.email
            ].some(value =>
                String(value || "").toLowerCase().includes(query)
            );

            const matchesSection =
                section === "all" || String(tenant.section || "").toLowerCase() === section;

            return matchesSearch && matchesSection;
        });

        if (filtered.length === 0) {
            tenantTableBody.innerHTML = `
                <tr>
                    <td colspan="7" style="text-align:center;padding:24px;">
                        No tenant records found.
                    </td>
                </tr>`;
        } else {
            tenantTableBody.innerHTML = filtered.map(tenant => `
                <tr>
                    <td>${escapeHTML(tenant.fullName)}</td>
                    <td>${escapeHTML(tenant.stallNo || "Not assigned")}</td>
                    <td>${escapeHTML(tenant.section || "—")}</td>
                    <td>${escapeHTML(tenant.mobile || "—")}</td>
                    <td>${balanceCell(tenant)}</td>
                    <td>
                        <span class="tenant-status">
                            ${escapeHTML(tenantStatus(tenant))}
                        </span>
                    </td>
                    <td>
                        <div class="tm-row-actions">
                            <button type="button"
                                class="tenant-billing-btn"
                                data-tenant-id="${escapeHTML(tenant.id)}">
                                Billing
                            </button>
                            <button type="button"
                                class="tenant-view-btn"
                                data-tenant-id="${escapeHTML(tenant.id)}">
                                View
                            </button>
                            <button type="button"
                                class="tenant-edit-btn"
                                data-tenant-id="${escapeHTML(tenant.id)}">
                                Edit
                            </button>
                            <button type="button"
                                class="tenant-contract-btn"
                                data-tenant-id="${escapeHTML(tenant.id)}">
                                Contract
                            </button>
                            ${tenant.stallId ? `
                            <button type="button"
                                class="tenant-release-btn"
                                data-stall-id="${escapeHTML(tenant.stallId)}"
                                data-tenant-id="${escapeHTML(tenant.id)}">
                                Remove stall
                            </button>` : ""}
                        </div>
                    </td>
                </tr>
            `).join("");
        }

        if (entriesText) {
            entriesText.textContent =
                `Showing ${filtered.length} of ${tenants.length} entries`;
        }
    }

    /* ---------- assign modal ---------- */

    function renderTenantChoices() {
        if (!tenantListBody) return;

        const query = (tenantSearch?.value || "").trim().toLowerCase();

        const filtered = freeTenants.filter(tenant =>
            `${tenant.fullName} ${tenant.mobile || ""} ${tenant.email || ""}`
                .toLowerCase().includes(query)
        );

        if (filtered.length === 0) {
            tenantListBody.innerHTML = `
                <tr>
                    <td colspan="4" style="text-align:center;padding:18px;">
                        No renters waiting for a stall.
                    </td>
                </tr>`;
            return;
        }

        tenantListBody.innerHTML = filtered.map(tenant => `
            <tr>
                <td>${escapeHTML(tenant.fullName)}</td>
                <td>${escapeHTML(tenant.mobile || "—")}</td>
                <td>${escapeHTML(tenant.email || "—")}</td>
                <td>
                    <button type="button"
                        class="tenant-select-btn${selectedTenant && selectedTenant.id === tenant.id ? " selected" : ""}"
                        data-tenant-id="${escapeHTML(tenant.id)}">
                        Select
                    </button>
                </td>
            </tr>
        `).join("");
    }

    function renderVacantStalls() {
        if (!vacantStallTableBody) return;

        const query = (stallSearch?.value || "").trim().toLowerCase();

        const shown = vacantStalls.filter(stall =>
            [stall.stallNo, stall.section, stall.monthlyRate].join(" ").toLowerCase().includes(query)
        );

        if (shown.length === 0) {
            vacantStallTableBody.innerHTML = `
                <tr>
                    <td colspan="5" style="text-align:center;padding:18px;">
                        No vacant stalls available.
                    </td>
                </tr>`;
            return;
        }

        vacantStallTableBody.innerHTML = shown.map(stall => `
            <tr>
                <td>${escapeHTML(stall.stallNo)}</td>
                <td>${escapeHTML(stall.section)}</td>
                <td>${escapeHTML(peso(stall.monthlyRate))}</td>
                <td>Available</td>
                <td>
                    <button type="button"
                        class="tenant-assign-stall-btn"
                        data-stall-id="${escapeHTML(stall.id)}">
                        Assign
                    </button>
                </td>
            </tr>
        `).join("");
    }

    // Open Assign Tenant modal
    window.openAssignModal = function () {
        selectedTenant = null;
        assignModal.classList.add("show");
        assignModal.style.display = "flex";

        loadAssignLists();
    };

    // Close Assign Tenant modal
    window.closeAssignModal = function () {
        assignModal.classList.remove("show");
        assignModal.style.display = "none";
        selectedTenant = null;
    };

    // Close tenant profile modal
    window.closeViewModal = function () {
        const viewModal = document.getElementById("viewModal");
        if (viewModal) {
            viewModal.classList.remove("show");
            viewModal.style.display = "none";
        }
    };

    // Select a renter, then click Assign beside a vacant stall.
    if (tenantListBody) {
        tenantListBody.addEventListener("click", function (event) {
            const button = event.target.closest(".tenant-select-btn");
            if (!button) return;

            selectedTenant = freeTenants.find(tenant =>
                String(tenant.id) === button.dataset.tenantId
            ) || null;

            if (!selectedTenant) {
                showTenantMessage(
                    "Tenant not found",
                    "Please refresh the list and select the tenant again.",
                    "error"
                );
                return;
            }

            tenantListBody.querySelectorAll(".tenant-select-btn")
                .forEach(item => item.classList.toggle("selected", item === button));

            showTenantMessage(
                "Tenant selected",
                `Selected: ${selectedTenant.fullName}. Now click Assign beside a vacant stall.`,
                "success"
            );
        });
    }

    // Assign the selected tenant to the chosen vacant stall.
    if (vacantStallTableBody) {
        vacantStallTableBody.addEventListener("click", async function (event) {
            const button = event.target.closest(".tenant-assign-stall-btn");
            if (!button || busy) return;

            if (!selectedTenant) {
                showTenantMessage(
                    "Select a tenant first",
                    "Choose a renter from the tenant list before assigning a stall.",
                    "error"
                );
                return;
            }

            const stall = vacantStalls.find(item => String(item.id) === button.dataset.stallId);
            const tenant = selectedTenant;

            busy = true;
            const result = await api.stalls.assign(button.dataset.stallId, tenant.id);
            busy = false;

            if (!result.ok) {
                showTenantMessage("Could not assign", result.message, "error");
                selectedTenant = null;
                loadAssignLists();
                return;
            }

            selectedTenant = null;

            await Promise.all([loadTenants(), loadAssignLists()]);

            showTenantMessage(
                "Tenant assigned",
                `${tenant.fullName} has been assigned to ${stall ? stall.stallNo : result.data.stallNo}.`,
                "success"
            );
        });
    }

    /* ---------- table buttons ---------- */

    tenantTableBody.addEventListener("click", function (event) {
        const view = event.target.closest(".tenant-view-btn");
        const billing = event.target.closest(".tenant-billing-btn");
        const release = event.target.closest(".tenant-release-btn");
        const edit = event.target.closest(".tenant-edit-btn");
        const contract = event.target.closest(".tenant-contract-btn");

        if (edit) {
            const tenant = tenants.find(item => String(item.id) === edit.dataset.tenantId);
            if (tenant) editTenant(tenant);
            return;
        }

        if (contract) {
            const tenant = tenants.find(item => String(item.id) === contract.dataset.tenantId);
            if (tenant) openTenantContracts(tenant);
            return;
        }

        if (view) {
            const tenant = tenants.find(item => String(item.id) === view.dataset.tenantId);
            if (tenant) openTenantProfile(tenant);
            return;
        }

        if (billing) {
            openBillingHistory(billing.dataset.tenantId, billing);
            return;
        }

        if (release) {
            const tenant = tenants.find(item => String(item.id) === release.dataset.tenantId);
            if (!tenant) return;

            showTenantMessage(
                "Remove from stall",
                `Take ${tenant.fullName} out of stall ${tenant.stallNo}? The stall becomes vacant again.`,
                "info",
                async function () {
                    const result = await api.stalls.release(release.dataset.stallId);

                    if (!result.ok) {
                        showTenantMessage("Could not remove", result.message, "error");
                        loadTenants();
                        return;
                    }

                    await loadTenants();
                    showTenantMessage(
                        "Stall vacant",
                        `${tenant.fullName} no longer has stall ${tenant.stallNo}.`,
                        "success"
                    );
                },
                "Remove"
            );
        }
    });

    /* ---------- add / edit tenant, profile, contracts (ValcityForm) ---------- */

    function today() {
        const d = new Date();
        return d.getFullYear() + "-" + String(d.getMonth() + 1).padStart(2, "0") + "-" + String(d.getDate()).padStart(2, "0");
    }

    function tenantFields(tenant, withStatus) {
        const t = tenant || {};
        const fields = [
            { key: "fullName", label: "Full name", required: true, value: t.fullName, max: 120 },
            { key: "mobile", label: "Contact number", placeholder: "09XXXXXXXXX", value: t.mobile, max: 20 },
            { key: "email", label: "Email", type: "email", value: t.email, max: 120 },
            { key: "address", label: "Address", value: t.address, max: 255 },
            { key: "birthdate", label: "Birthdate", type: "date", value: t.birthdate, max: today() },
            { key: "businessName", label: "Business name", value: t.businessName, max: 120 },
            { key: "businessType", label: "Business type", value: t.businessType, max: 80 }
        ];
        if (withStatus) {
            fields.push({ key: "status", label: "Tenant status", type: "select", options: [["Active", "Active"], ["Inactive", "Inactive"]], value: t.status || "Active" });
        }
        return fields;
    }

    // Asks again with what was typed until it is saved or cancelled, so a server complaint never loses the form.
    async function runTenantForm(title, fieldsFor, save, doneTitle, doneText) {
        let current = null;
        for (;;) {
            const values = await window.ValcityForm.ask({
                title: title,
                confirmLabel: "Save tenant",
                fields: fieldsFor(current)
            });
            if (values === null) return;

            current = values;
            const result = await save(values);
            if (result.ok) {
                await loadTenants();
                showTenantMessage(doneTitle, doneText(result.data), "success");
                return;
            }
            showTenantMessage("Not saved", result.message || "The tenant could not be saved.", "error");
            await new Promise(resolve => setTimeout(resolve, 0));
        }
    }

    function addTenant() {
        if (!window.ValcityForm || busy) return;
        runTenantForm(
            "Add tenant",
            current => tenantFields(current, false),
            values => api.tenants.create(values),
            "Tenant added",
            data => `${data.fullName} was added. Use Assign Tenant to give them a stall.`
        );
    }

    function editTenant(tenant) {
        if (!window.ValcityForm || busy) return;
        runTenantForm(
            "Edit tenant",
            current => tenantFields(current ? Object.assign({}, tenant, current) : tenant, true),
            values => api.tenants.update(tenant.id, values),
            "Tenant updated",
            data => `${data.fullName}'s details were saved.`
        );
    }

    function openTenantProfile(tenant) {
        if (!window.ValcityForm) return;
        const el = window.ValcityForm.el;
        window.ValcityForm.show({
            title: "Tenant profile",
            closeLabel: "Close",
            build: function (box, close) {
                const grid = el("div", "vf-grid");
                [
                    ["Full name", tenant.fullName],
                    ["Assigned stall", tenant.stallNo || "Not assigned"],
                    ["Market section", tenant.section],
                    ["Contact number", tenant.mobile],
                    ["Email", tenant.email],
                    ["Address", tenant.address],
                    ["Birthdate", tenant.birthdate],
                    ["Business name", tenant.businessName],
                    ["Business type", tenant.businessType],
                    ["Tenant status", tenantStatus(tenant)],
                    ["Portal login", tenant.userId ? "Has a renter account" : "No account"]
                ].forEach(function (pair) {
                    const cell = el("div");
                    cell.append(el("span", "", pair[0]), document.createTextNode(pair[1] || "—"));
                    grid.appendChild(cell);
                });
                box.appendChild(grid);

                const actions = el("div", "vf-actions");
                [
                    ["Billing history", function () { close(); openBillingHistory(tenant.id, null); }],
                    ["View contract", function () { close(); openTenantContracts(tenant); }],
                    ["Edit tenant", function () { close(); editTenant(tenant); }]
                ].forEach(function (item) {
                    const button = el("button", "vf-btn small", item[0]);
                    button.type = "button";
                    button.addEventListener("click", item[1]);
                    actions.appendChild(button);
                });
                box.appendChild(actions);
            }
        });
    }

    function nextDay(iso) {
        const m = /^(\d{4})-(\d{2})-(\d{2})$/.exec(String(iso));
        if (!m) return "";
        const d = new Date(Date.UTC(Number(m[1]), Number(m[2]) - 1, Number(m[3]) + 1));
        return d.getUTCFullYear() + "-" + String(d.getUTCMonth() + 1).padStart(2, "0") + "-" + String(d.getUTCDate()).padStart(2, "0");
    }

    function oneYearAfter(startIso) {
        const m = /^(\d{4})-(\d{2})-(\d{2})$/.exec(String(startIso));
        if (!m) return "";
        const d = new Date(Date.UTC(Number(m[1]) + 1, Number(m[2]) - 1, Number(m[3]) - 1));
        return d.getUTCFullYear() + "-" + String(d.getUTCMonth() + 1).padStart(2, "0") + "-" + String(d.getUTCDate()).padStart(2, "0");
    }

    async function renewContract(contract, onDone) {
        const start = nextDay(contract.endDate);
        const values = await window.ValcityForm.ask({
            title: "Renew contract " + contract.code,
            text: "The new contract is for " + contract.tenantName + " on stall " + contract.stallNo + ". It starts after the current one ends.",
            confirmLabel: "Renew contract",
            fields: [
                { key: "startDate", label: "Start date", type: "date", value: start, required: true },
                { key: "endDate", label: "End date", type: "date", value: oneYearAfter(start), required: true },
                { key: "monthlyRent", label: "Monthly rental fee", type: "number", value: contract.monthlyRent, required: true }
            ]
        });
        if (values === null) return;

        const result = await api.contracts.renew(contract.id, {
            startDate: values.startDate,
            endDate: values.endDate,
            monthlyRent: Number(values.monthlyRent)
        });
        if (!result.ok) {
            showTenantMessage("Contract not renewed", result.message || "The contract could not be renewed.", "error");
            return;
        }
        showTenantMessage("Contract renewed", `${result.data.code} was created and renews ${contract.code}.`, "success");
        if (onDone) onDone();
    }

    function openTenantContracts(tenant) {
        if (!window.ValcityForm) return;
        const el = window.ValcityForm.el;

        window.ValcityForm.show({
            title: "Contracts of " + tenant.fullName,
            wide: true,
            closeLabel: "Close",
            build: function (box) {
                async function fill() {
                    box.textContent = "Loading...";
                    const result = await api.contracts.list({ tenantId: tenant.id });
                    box.textContent = "";

                    if (!result.ok) {
                        box.appendChild(el("p", "vf-text", result.message || "The contracts could not be loaded."));
                        return;
                    }
                    if (result.data.length === 0) {
                        box.appendChild(el("p", "vf-text", "This tenant has no contract yet. Create one on the Lease / Contract page."));
                        return;
                    }

                    const wrap = el("div", "vf-table-wrap");
                    const table = el("table", "vf-table");
                    const head = el("tr");
                    ["Contract", "Stall", "Start", "End", "Monthly fee", "Status", ""].forEach(label => head.appendChild(el("th", "", label)));
                    const thead = el("thead");
                    thead.appendChild(head);
                    table.appendChild(thead);

                    const body = el("tbody");
                    result.data.forEach(function (c) {
                        const tr = el("tr");
                        [c.code + (c.renewedFrom ? " (renews " + c.renewedFrom + ")" : ""), c.stallNo, longDate(c.startDate), longDate(c.endDate), peso(c.monthlyRent), c.status]
                            .forEach(text => tr.appendChild(el("td", "", text)));

                        const actions = el("td");
                        const print = el("button", "vf-btn small plain", "Print");
                        print.type = "button";
                        print.addEventListener("click", function () { if (window.ValcityPrint) window.ValcityPrint.contract(c); });
                        actions.appendChild(print);

                        if (c.status !== "Terminated") {
                            const renew = el("button", "vf-btn small", "Renew");
                            renew.type = "button";
                            renew.style.marginLeft = "6px";
                            renew.addEventListener("click", function () { renewContract(c, fill); });
                            actions.appendChild(renew);
                        }
                        tr.appendChild(actions);
                        body.appendChild(tr);
                    });
                    table.appendChild(body);
                    wrap.appendChild(table);
                    box.appendChild(wrap);
                }
                fill();
            }
        });
    }

    const assignButton = document.getElementById("assignTenantBtn");
    if (assignButton && window.ValcityForm) {
        const addButton = document.createElement("button");
        addButton.type = "button";
        addButton.className = "tm-add-btn";
        addButton.id = "addTenantBtn";
        addButton.textContent = "Add Tenant";
        addButton.style.marginRight = "8px";
        addButton.addEventListener("click", addTenant);
        assignButton.parentNode.insertBefore(addButton, assignButton);
    }

    /* ---------- billing history, month by month for one tenant ---------- */

    const historyModal = document.getElementById("billingHistoryModal");
    const historyTitle = document.getElementById("bhTitle");
    const historySub = document.getElementById("bhSub");
    const historyYear = document.getElementById("bhYear");
    const historySummary = document.getElementById("bhSummary");
    const historyBody = document.getElementById("bhBody");
    const historyClose = document.getElementById("bhClose");

    let historyTenantId = null;
    let historyOpener = null;
    let historyData = null;

    function longDate(iso) {
        if (!iso) return "—";
        const date = new Date(iso + "T00:00:00");
        if (Number.isNaN(date.getTime())) return iso;
        return date.toLocaleDateString("en-PH", { year: "numeric", month: "short", day: "numeric" });
    }

    function renderBillingHistory() {
        if (!historyModal || !historyData) return;

        const data = historyData;
        const totals = data.totals;
        const year = data.year;

        historyYear.innerHTML = data.years.map(item =>
            `<option value="${escapeHTML(item)}"${item === year ? " selected" : ""}>${escapeHTML(item)}</option>`
        ).join("");

        historyTitle.textContent = data.tenant.fullName || "Tenant";
        historySub.textContent = [
            data.tenant.stallNo ? "Stall " + data.tenant.stallNo : "No stall assigned",
            data.tenant.section
        ].filter(Boolean).join(" · ");

        historySummary.innerHTML = [
            ["Billed in " + year, peso(totals.billed), ""],
            ["Paid in " + year, peso(totals.paid), "paid"],
            ["Owed in " + year, peso(totals.balance), totals.balance > 0 ? "owed" : ""],
            ["Overdue months", String(totals.overdueCount), totals.overdueCount > 0 ? "late" : ""]
        ].map(item => `
            <div class="bh-tile ${item[2]}">
                <span class="bh-tile-label">${escapeHTML(item[0])}</span>
                <strong class="bh-tile-value">${escapeHTML(item[1])}</strong>
            </div>
        `).join("");

        historyBody.innerHTML = data.months.map(function (month) {
            const bill = month.bill;
            const status = month.status;
            const badge = status === "Not billed"
                ? '<span class="tm-muted">Not billed</span>'
                : `<span class="bill-badge ${status.toLowerCase()}">${escapeHTML(status === "Pending" ? "Unpaid" : status)}</span>`;

            const action = bill && status !== "Paid"
                ? `<button type="button" class="bh-pay-btn" data-bill-id="${escapeHTML(bill.id)}">Mark paid</button>`
                : "";

            return `
                <tr class="${bill ? "" : "bh-empty-month"}">
                    <td>${escapeHTML(month.label)}</td>
                    <td>${bill ? escapeHTML(longDate(bill.dueDate)) : "—"}</td>
                    <td>${bill ? escapeHTML(peso(bill.amount)) : "—"}</td>
                    <td>${badge}</td>
                    <td>${bill && status === "Paid" ? escapeHTML(longDate(bill.paidDate)) : "—"}</td>
                    <td class="bill-or">${bill && status === "Paid" && bill.orNumber ? escapeHTML(bill.orNumber) : "—"}</td>
                    <td>${action}</td>
                </tr>`;
        }).join("");
    }

    async function loadBillingHistory(year) {
        const result = await api.billing.tenantHistory(historyTenantId, year);

        if (!result.ok) {
            closeBillingHistory();
            showTenantMessage("Billing history", result.message, "error");
            return;
        }

        historyData = result.data;
        renderBillingHistory();
    }

    async function openBillingHistory(tenantId, opener) {
        if (!historyModal || !api) return;

        historyTenantId = tenantId;
        historyOpener = opener || null;
        historyData = null;

        await loadBillingHistory("");

        if (!historyData) return;

        historyModal.classList.add("show");
        historyModal.setAttribute("aria-hidden", "false");
        document.body.classList.add("modal-open");
        historyClose.focus();
    }

    function closeBillingHistory() {
        if (!historyModal) return;

        historyModal.classList.remove("show");
        historyModal.setAttribute("aria-hidden", "true");
        document.body.classList.remove("modal-open");
        historyTenantId = null;
        historyData = null;

        if (historyOpener && document.contains(historyOpener)) {
            historyOpener.focus();
        }
        historyOpener = null;
    }

    if (historyModal) {
        historyYear.addEventListener("change", function () {
            loadBillingHistory(historyYear.value);
        });
        historyClose.addEventListener("click", closeBillingHistory);

        historyModal.addEventListener("click", function (event) {
            if (event.target === historyModal) closeBillingHistory();
        });

        document.addEventListener("keydown", function (event) {
            if (event.key === "Escape" && historyModal.classList.contains("show")) {
                closeBillingHistory();
            }
        });

        historyBody.addEventListener("click", async function (event) {
            const button = event.target.closest(".bh-pay-btn");
            if (!button || busy || !historyData) return;

            const month = historyData.months.find(function (item) {
                return item.bill && String(item.bill.id) === String(button.dataset.billId);
            });
            if (!month) return;

            // Same Record Payment dialog as the Billing page: OR number, date and a confirm.
            window.ValcityPayDialog.open(month.bill, function (paid) {
                if (!paid) {
                    showTenantMessage("Bill already paid", "That bill was already paid or changed by someone else. The list has been reloaded.", "warning");
                }
                if (historyData) loadBillingHistory(historyData.year);
                loadTenants();
            });
        });
    }


    /* ---------- search, filter, refresh ---------- */

    if (searchInput) searchInput.addEventListener("input", renderTenantTable);
    if (sectionFilter) sectionFilter.addEventListener("change", renderTenantTable);
    if (tenantSearch) tenantSearch.addEventListener("input", renderTenantChoices);
    if (stallSearch) stallSearch.addEventListener("input", renderVacantStalls);

    // New renters and stall changes from other devices show up when the tab returns,
    // and every 30 seconds while it is open.
    document.addEventListener("visibilitychange", function () {
        if (!document.hidden) loadTenants();
    });

    setInterval(function () {
        if (!document.hidden && !busy) loadTenants();
    }, 30000);

    renderTenantTable();
    loadTenants();

})();



// =====================================================
// LEASE / CONTRACT MANAGEMENT
// Contracts live in the MySQL database and are read and
// changed through the PHP API. The server refuses a
// contract whose dates overlap another one on the same stall.
// =====================================================

document.addEventListener("DOMContentLoaded", function () {
    const createModal = document.getElementById("createModal");
    const viewModal = document.getElementById("viewModal");
    const editModal = document.getElementById("editModal");

    const openContractBtn = document.getElementById("openContractModal");
    const contractForm = document.getElementById("contractForm");
    const editContractForm = document.getElementById("editContractForm");

    const contractTableBody = document.getElementById("contractTableBody");
    const contractSearch = document.getElementById("contractSearch");
    const statusFilter = document.getElementById("statusFilter");
    const entriesText = document.getElementById("lcEntriesText");

    const stallSelect = document.getElementById("stallSelect");
    const tenantPick = document.getElementById("contractTenant");
    const monthlyRent = document.getElementById("monthlyRent");
    const startDate = document.getElementById("startDate");
    const endDate = document.getElementById("endDate");

    const editStallSelect = document.getElementById("editStallSelect");
    const editTenantName = document.getElementById("editTenantName");
    const editMonthlyRent = document.getElementById("editMonthlyRent");
    const editStartDate = document.getElementById("editStartDate");
    const editEndDate = document.getElementById("editEndDate");

    // Run only on the Lease / Contract page
    if (!contractTableBody || !contractForm) return;

    const api = window.ValcityAPI;

    let contracts = [];
    let stalls = [];          // all stalls; a vacant one is given to the chosen tenant when the contract is saved
    let tenantsList = [];     // active tenants who can be chosen for a contract
    let loaded = false;
    let loadError = "";
    let editingContractId = null;
    let renewingFromId = null;   // set while the Create window is used to renew a contract
    let viewingContract = null;  // the contract open in the View window (for Print)
    let saving = false;

    // -----------------------------------------
    // MESSAGES (a small box in the page's own style)
    // -----------------------------------------
    function dialog(title, message, confirmLabel, onConfirm) {
        const overlay = document.createElement("div");
        overlay.className = "lc-modal-overlay show";
        overlay.setAttribute("role", "alertdialog");
        overlay.setAttribute("aria-modal", "true");

        const box = document.createElement("div");
        box.className = "lc-modal";

        const head = document.createElement("div");
        head.className = "lc-modal-header";
        const h = document.createElement("h3");
        h.textContent = title;
        head.appendChild(h);

        const text = document.createElement("p");
        text.textContent = message;
        text.style.margin = "0 0 18px";
        text.style.lineHeight = "1.5";

        const actions = document.createElement("div");
        actions.className = "lc-modal-actions";

        function close() {
            overlay.remove();
        }

        if (onConfirm) {
            const cancel = document.createElement("button");
            cancel.type = "button";
            cancel.className = "lc-cancel-btn";
            cancel.textContent = "Cancel";
            cancel.addEventListener("click", close);
            actions.appendChild(cancel);
        }

        const ok = document.createElement("button");
        ok.type = "button";
        ok.className = "lc-save-btn";
        ok.textContent = confirmLabel || "OK";
        ok.addEventListener("click", function () {
            close();
            if (onConfirm) onConfirm();
        });
        actions.appendChild(ok);

        box.append(head, text, actions);
        overlay.appendChild(box);
        document.body.appendChild(overlay);
        ok.focus();
    }

    function notify(title, message) {
        dialog(title, message, "OK", null);
    }

    // -----------------------------------------
    // LOAD FROM THE SERVER
    // -----------------------------------------
    async function loadAll() {
        if (!api) {
            loadError = "The API file did not load. Check that shared/valcity_api.js is in the project.";
            renderContracts();
            return;
        }

        const [contractResult, stallResult, tenantResult] = await Promise.all([
            api.contracts.list(),
            api.stalls.list(),
            api.tenants.list()
        ]);

        if (contractResult.status === 401 || contractResult.status === 403) {
            window.location.replace("index.html");
            return;
        }

        if (contractResult.ok) {
            contracts = contractResult.data;
            loaded = true;
            loadError = "";
        } else {
            loadError = contractResult.message || "The contracts could not be loaded.";
        }

        if (stallResult.ok) {
            stalls = stallResult.data;
        }

        if (tenantResult.ok) {
            tenantsList = tenantResult.data.filter(tenant => tenant.status === "Active");
        }

        renderContracts();
    }

    function findContract(id) {
        return contracts.find(item => String(item.id) === String(id)) || null;
    }

    function findStall(id) {
        return stalls.find(item => String(item.id) === String(id)) || null;
    }

    // -----------------------------------------
    // HELPERS
    // -----------------------------------------
    function formatDate(value) {
        if (!value) return "—";

        const date = new Date(value + "T00:00:00");

        if (Number.isNaN(date.getTime())) return value;

        return date.toLocaleDateString("en-PH", {
            year: "numeric",
            month: "short",
            day: "numeric"
        });
    }

    function escapeHTML(value) {
        return String(value ?? "").replace(/[&<>"']/g, char => ({
            "&": "&amp;",
            "<": "&lt;",
            ">": "&gt;",
            '"': "&quot;",
            "'": "&#39;"
        })[char]);
    }

    function showModal(modal) {
        if (!modal) return;

        modal.classList.add("show");
        modal.setAttribute("aria-hidden", "false");
        document.body.classList.add("modal-open");
    }

    function hideModal(modal) {
        if (!modal) return;

        modal.classList.remove("show");
        modal.setAttribute("aria-hidden", "true");

        if (!document.querySelector(".lc-modal-overlay.show")) {
            document.body.classList.remove("modal-open");
        }
    }

    // Preserve the names used by the HTML onclick attributes.
    window.closeCreate = function () {
        hideModal(createModal);
        renewingFromId = null;
        const heading = createModal ? createModal.querySelector(".lc-modal-header h3") : null;
        if (heading) heading.textContent = "Create Contract";
    };

    window.closeView = function () {
        hideModal(viewModal);
    };

    window.closeEdit = function () {
        hideModal(editModal);
        editingContractId = null;
    };

    function calculateEndDate(startValue, target) {
        if (!startValue || !target) {
            if (target) target.value = "";
            return;
        }

        const match = /^(\d{4})-(\d{2})-(\d{2})$/.exec(String(startValue).trim());
        if (!match) {
            target.value = "";
            return;
        }

        const y = Number(match[1]);
        const m = Number(match[2]);
        const d = Number(match[3]);
        const startUtc = new Date(Date.UTC(y, m - 1, d));
        if (
            startUtc.getUTCFullYear() !== y ||
            startUtc.getUTCMonth() !== m - 1 ||
            startUtc.getUTCDate() !== d
        ) {
            target.value = "";
            return;
        }

        // Default to a 1-year term ending the day before the anniversary (start + 1 year - 1 day)
        // in UTC so renewals on the anniversary never overlap and leap days never overflow.
        const endUtc = new Date(Date.UTC(y + 1, m - 1, d - 1));
        const year = endUtc.getUTCFullYear();
        const month = String(endUtc.getUTCMonth() + 1).padStart(2, "0");
        const day = String(endUtc.getUTCDate()).padStart(2, "0");

        target.value = `${year}-${month}-${day}`;
    }

    // -----------------------------------------
    // STALL DROPDOWNS
    // Only a stall that has a tenant can take a contract.
    // -----------------------------------------
    // forTenantId (create form): the stalls that tenant can take, i.e. their own stall or a vacant one.
    function populateStallOptions(select, selectedId = "", forTenantId = "") {
        if (!select) return;

        select.innerHTML = '<option value="">Select Stall</option>';

        const usable = stalls.filter(stall => forTenantId === ""
            ? stall.tenantId !== null
            : String(stall.tenantId) === String(forTenantId) || stall.status === "Vacant");

        if (usable.length === 0) {
            select.innerHTML +=
                '<option value="" disabled>No stalls available for this tenant.</option>';
            return;
        }

        usable.forEach(stall => {
            const option = document.createElement("option");
            option.value = String(stall.id);
            option.textContent = stall.tenantId !== null
                ? `${stall.stallNo} — ${stall.tenantName}`
                : `${stall.stallNo} — Available`;

            if (String(stall.id) === String(selectedId)) {
                option.selected = true;
            }

            select.appendChild(option);
        });
    }

    function populateTenantOptions(selectedId = "") {
        if (!tenantPick) return;

        tenantPick.innerHTML = '<option value="">Select Tenant</option>';
        tenantsList.forEach(tenant => {
            const option = document.createElement("option");
            option.value = String(tenant.id);
            option.textContent = tenant.stallNo ? `${tenant.fullName} (stall ${tenant.stallNo})` : tenant.fullName;
            if (String(tenant.id) === String(selectedId)) option.selected = true;
            tenantPick.appendChild(option);
        });
    }

    function updateTenantDetails(select, rentField) {
        const stall = findStall(select.value);

        if (rentField) {
            rentField.value = stall ? stall.monthlyRate : "";
        }
    }

    // -----------------------------------------
    // RENDER CONTRACT TABLE
    // -----------------------------------------
    function renderContracts() {
        if (!loaded) {
            contractTableBody.innerHTML = `
                <tr>
                    <td colspan="7" style="text-align:center;padding:24px;">
                        ${escapeHTML(loadError || "Loading contracts...")}
                    </td>
                </tr>
            `;
            if (entriesText) entriesText.textContent = "";
            return;
        }

        const search = (contractSearch?.value || "").trim().toLowerCase();
        const selectedStatus = (statusFilter?.value || "all").toLowerCase();

        const filtered = contracts.filter(contract => {
            const status = contract.status.toLowerCase();

            const matchesStatus =
                selectedStatus === "all" || status === selectedStatus;

            const searchable = [
                contract.code,
                contract.tenantName,
                contract.stallNo,
                contract.startDate,
                contract.endDate,
                status
            ].join(" ").toLowerCase();

            return matchesStatus && searchable.includes(search);
        });

        if (filtered.length === 0) {
            contractTableBody.innerHTML = `
                <tr>
                    <td colspan="7" style="text-align:center;padding:24px;">
                        No contracts found.
                    </td>
                </tr>
            `;
        } else {
            contractTableBody.innerHTML = filtered.map(contract => `
                <tr>
                    <td>${escapeHTML(contract.code)}</td>
                    <td>${escapeHTML(contract.tenantName)}</td>
                    <td>${escapeHTML(contract.stallNo)}</td>
                    <td>${escapeHTML(formatDate(contract.startDate))}</td>
                    <td>${escapeHTML(formatDate(contract.endDate))}</td>
                    <td>
                        <span class="lc-status lc-status-${escapeHTML(contract.status.toLowerCase())}">
                            ${escapeHTML(contract.status)}
                        </span>
                    </td>
                    <td>
                        <button type="button" class="lc-action-btn"
                            data-action="view" data-id="${escapeHTML(contract.id)}">
                            View
                        </button>
                        <button type="button" class="lc-action-btn"
                            data-action="print" data-id="${escapeHTML(contract.id)}">
                            Print
                        </button>
                        ${contract.status === "Terminated" ? "" : `
                        <button type="button" class="lc-action-btn"
                            data-action="renew" data-id="${escapeHTML(contract.id)}">
                            Renew
                        </button>
                        <button type="button" class="lc-action-btn"
                            data-action="edit" data-id="${escapeHTML(contract.id)}">
                            Edit
                        </button>
                        <button type="button" class="lc-action-btn"
                            data-action="terminate" data-id="${escapeHTML(contract.id)}">
                            End
                        </button>`}
                        <button type="button" class="lc-action-btn"
                            data-action="delete" data-id="${escapeHTML(contract.id)}">
                            Delete
                        </button>
                    </td>
                </tr>
            `).join("");
        }

        if (entriesText) {
            entriesText.textContent =
                `Showing ${filtered.length} of ${contracts.length} entries`;
        }
    }

    // -----------------------------------------
    // CREATE CONTRACT
    // -----------------------------------------
    openContractBtn?.addEventListener("click", function () {
        window.closeCreate();
        contractForm.reset();

        populateTenantOptions();
        populateStallOptions(stallSelect, "", "");
        if (endDate) endDate.value = "";

        showModal(createModal);
    });

    // Choosing a tenant narrows the stalls to their own stall or a vacant one.
    tenantPick?.addEventListener("change", function () {
        const tenant = tenantsList.find(item => String(item.id) === tenantPick.value);
        populateStallOptions(stallSelect, tenant && tenant.stallId ? tenant.stallId : "", tenantPick.value);
        updateTenantDetails(stallSelect, monthlyRent);
    });

    // Choosing a stall that already has a tenant picks that tenant.
    stallSelect?.addEventListener("change", function () {
        const stall = findStall(stallSelect.value);
        if (stall && stall.tenantId !== null && tenantPick) tenantPick.value = String(stall.tenantId);
        updateTenantDetails(stallSelect, monthlyRent);
    });

    startDate?.addEventListener("change", function () {
        calculateEndDate(startDate.value, endDate);
    });

    // Checks the form on the page, then sends it. Returns the server's answer or null.
    async function send(fields, save, modal, doneTitle, doneText) {
        if (!api || saving) return;

        if (fields.tenantId !== undefined && !fields.tenantId) {
            notify("Tenant required", "Please select the tenant for this contract.");
            return;
        }
        if (!findStall(fields.stallId)) {
            notify("Stall required", "Please select a valid stall.");
            return;
        }
        if (fields.monthlyRent === "" || !(Number(fields.monthlyRent) > 0)) {
            notify("Monthly rent", "Please enter a monthly rent greater than 0.");
            return;
        }
        if (!fields.startDate || !fields.endDate) {
            notify("Start date", "Please select the contract start date.");
            return;
        }
        if (fields.endDate <= fields.startDate) {
            notify("Dates", "End date must be after the start date.");
            return;
        }

        saving = true;
        const result = await save({
            ...(fields.tenantId ? { tenantId: Number(fields.tenantId) } : {}),
            stallId: Number(fields.stallId),
            monthlyRent: Number(fields.monthlyRent),
            startDate: fields.startDate,
            endDate: fields.endDate
        });
        saving = false;

        if (!result.ok) {
            notify("Contract not saved", result.message);
            if (result.status === 404) loadAll();
            return;
        }

        hideModal(modal);
        await loadAll();
        notify(doneTitle, doneText(result.data));
    }

    contractForm.addEventListener("submit", function (event) {
        event.preventDefault();

        send(
            {
                ...(renewingFromId ? {} : { tenantId: tenantPick.value }),
                stallId: stallSelect.value,
                monthlyRent: monthlyRent.value,
                startDate: startDate.value,
                endDate: endDate.value
            },
            fields => renewingFromId ? api.contracts.renew(renewingFromId, fields) : api.contracts.create(fields),
            createModal,
            renewingFromId ? "Contract renewed" : "Contract created",
            data => renewingFromId
                ? `Contract ${data.code} renews ${data.renewedFrom || "the earlier contract"} for ${data.tenantName} on ${data.stallNo}.`
                : `Contract ${data.code} was created for ${data.tenantName} on ${data.stallNo}.`
        ).then(function () {
            if (!createModal.classList.contains("show")) window.closeCreate();
        });
    });

    // -----------------------------------------
    // VIEW, EDIT, END, DELETE CONTRACTS
    // -----------------------------------------
    contractTableBody.addEventListener("click", function (event) {
        const button = event.target.closest("button[data-action]");
        if (!button) return;

        const contract = findContract(button.dataset.id);

        if (!contract) return;

        if (button.dataset.action === "print") {
            if (window.ValcityPrint) window.ValcityPrint.contract(contract);
            return;
        }

        if (button.dataset.action === "renew") {
            window.closeCreate();
            renewingFromId = contract.id;
            contractForm.reset();
            populateStallOptions(stallSelect, contract.stallId);
            Array.from(stallSelect.options).forEach(option => {
                if (option.value !== "" && String(option.value) !== String(contract.stallId)) option.disabled = true;
            });
            populateTenantOptions(contract.tenantId);
            Array.from(tenantPick.options).forEach(option => {
                if (option.value !== "" && String(option.value) !== String(contract.tenantId)) option.disabled = true;
            });
            monthlyRent.value = contract.monthlyRent;

            // The renewal starts the day after the current contract ends and runs one year.
            const m = /^(\d{4})-(\d{2})-(\d{2})$/.exec(contract.endDate);
            const next = new Date(Date.UTC(Number(m[1]), Number(m[2]) - 1, Number(m[3]) + 1));
            startDate.value = next.getUTCFullYear() + "-" +
                String(next.getUTCMonth() + 1).padStart(2, "0") + "-" +
                String(next.getUTCDate()).padStart(2, "0");
            calculateEndDate(startDate.value, endDate);

            const heading = createModal.querySelector(".lc-modal-header h3");
            if (heading) heading.textContent = "Renew Contract " + contract.code;
            showModal(createModal);
            return;
        }

        if (button.dataset.action === "view") {
            document.getElementById("viewCode").textContent = contract.code;
            document.getElementById("viewTenant").textContent = contract.tenantName;
            document.getElementById("viewStall").textContent = contract.stallNo;
            document.getElementById("viewStart").textContent =
                formatDate(contract.startDate);
            document.getElementById("viewEnd").textContent =
                formatDate(contract.endDate);
            document.getElementById("viewStatus").textContent =
                contract.status;
            viewingContract = contract;

            showModal(viewModal);
        }

        if (button.dataset.action === "edit") {
            editingContractId = contract.id;

            populateStallOptions(editStallSelect, contract.stallId);
            // A contract stays with its tenant's stall; for another stall, create a new contract.
            Array.from(editStallSelect.options).forEach(option => {
                if (option.value !== "" && String(option.value) !== String(contract.stallId)) option.disabled = true;
            });

            editTenantName.value = contract.tenantName;
            editMonthlyRent.value = contract.monthlyRent;
            editStartDate.value = contract.startDate;
            editEndDate.value = contract.endDate;

            showModal(editModal);
        }

        if (button.dataset.action === "terminate") {
            dialog(
                "End contract",
                `End contract ${contract.code}? It stays on record, but the stall can then take a new contract.`,
                "End contract",
                async function () {
                    const result = await api.contracts.terminate(contract.id);

                    if (!result.ok) {
                        notify("Contract not ended", result.message);
                    }
                    loadAll();
                }
            );
        }

        if (button.dataset.action === "delete") {
            dialog(
                "Delete contract",
                `Delete contract ${contract.code}? This cannot be undone. Use End contract to keep the record.`,
                "Delete",
                async function () {
                    const result = await api.contracts.remove(contract.id);

                    if (!result.ok) {
                        notify("Contract not deleted", result.message);
                    }
                    loadAll();
                }
            );
        }
    });

    // -----------------------------------------
    // UPDATE CONTRACT
    // -----------------------------------------
    editStallSelect?.addEventListener("change", function () {
        updateTenantDetails(
            editStallSelect,
            editTenantName,
            editMonthlyRent
        );
    });

    editStartDate?.addEventListener("change", function () {
        calculateEndDate(editStartDate.value, editEndDate);
    });

    editContractForm?.addEventListener("submit", function (event) {
        event.preventDefault();

        if (editingContractId === null) {
            notify("Contract not found", "Please close this window and try again.");
            return;
        }

        const id = editingContractId;

        send(
            {
                stallId: editStallSelect.value,
                monthlyRent: editMonthlyRent.value,
                startDate: editStartDate.value,
                endDate: editEndDate.value
            },
            fields => api.contracts.update(id, fields),
            editModal,
            "Contract updated",
            data => `Contract ${data.code} was updated.`
        ).then(function () {
            if (!editModal.classList.contains("show")) editingContractId = null;
        });
    });

    document.getElementById("viewPrintBtn")?.addEventListener("click", function () {
        if (viewingContract && window.ValcityPrint) window.ValcityPrint.contract(viewingContract);
    });

    // -----------------------------------------
    // SEARCH AND FILTER
    // -----------------------------------------
    contractSearch?.addEventListener("input", renderContracts);
    statusFilter?.addEventListener("change", renderContracts);

    // -----------------------------------------
    // CLOSE MODALS
    // -----------------------------------------
    [[createModal, window.closeCreate], [viewModal, window.closeView], [editModal, window.closeEdit]].forEach(([modal, closeFn]) => {
        modal?.addEventListener("click", function (event) {
            if (event.target === modal) closeFn();
        });
    });

    // -----------------------------------------
    // INITIAL DISPLAY
    // -----------------------------------------
    renderContracts();
    loadAll();

    document.addEventListener("visibilitychange", function () {
        if (!document.hidden && !saving) loadAll();
    });
});



document.addEventListener("DOMContentLoaded", function () {
    // ==========================================
    // BILLING MANAGEMENT
    // Bills live in the MySQL database (PHP API): one bill per
    // tenant per month, linked to the tenant by ID.
    // Pending and Overdue are worked out from the
    // due date, so they never go out of date.
    // ==========================================
    const billingTableBody = document.getElementById("billingTableBody");

    const billingModal = document.getElementById("billingModal");
    const viewBillingModal = document.getElementById("viewBillingModal");
    const editBillingModal = document.getElementById("editBillingModal");
    const deleteBillingModal = document.getElementById("deleteBillingModal");
    const generateBillingModal = document.getElementById("generateBillingModal");

    function openModal(modal) {
        if (modal) {
            modal.style.display = "flex";
            modal.setAttribute("aria-hidden", "false");
        }
    }

    function closeModal(modal) {
        if (modal) {
            modal.style.display = "none";
            modal.setAttribute("aria-hidden", "true");
        }
    }

    (function initBilling() {
        if (!billingTableBody) return;

        const api = window.ValcityAPI;

        const searchBilling = document.getElementById("searchBilling");
        const filterMonth = document.getElementById("filterMonth");
        const filterYear = document.getElementById("filterYear");
        const filterStatus = document.getElementById("filterStatus");
        const billingEntries = document.getElementById("billingEntries");
        const billingTotals = document.getElementById("billingTotals");

        const createBillingForm = document.getElementById("createBillingForm");
        const editBillingForm = document.getElementById("editBillingForm");
        const generateBillingForm = document.getElementById("generateBillingForm");

        const tenantSelect = document.getElementById("tenantSelect");
        const stallInput = document.getElementById("stallInput");
        const billingMonth = document.getElementById("billingMonth");
        const amountDue = document.getElementById("amountDue");
        const paymentStatus = document.getElementById("paymentStatus");
        const createBillingHint = document.getElementById("createBillingHint");

        const editStatus = document.getElementById("editBillingStatus");
        const editPaidField = document.getElementById("editPaidField");

        let bills = [];
        let loaded = false;
        let loadError = "";
        let selectedDeleteId = null;
        let amountTouched = false;
        let busy = false;
        let suggestToken = 0;

        function notify(title, message, type, callback) {
            showMessage(title, message, type || "warning", callback);
        }

        const MONTHS = ["January", "February", "March", "April", "May", "June",
            "July", "August", "September", "October", "November", "December"];

        function monthLabel(period) {
            const parts = String(period || "").split("-");
            return parts.length === 2 ? MONTHS[Number(parts[1]) - 1] + " " + parts[0] : String(period || "");
        }

        // The owner's words: a bill that is not paid and not late is "Unpaid".
        function statusLabel(status) {
            return status === "Pending" ? "Unpaid" : status;
        }

        // Years offered in the Year selectors: this year, every year that has a bill, and the next.
        function fillYearSelect(select, years, keepAll, selected) {
            if (!select) return;
            const now = new Date().getFullYear();
            const set = new Set(years.concat([now]));
            const list = Array.from(set).sort(function (a, b) { return b - a; });
            const previous = selected !== undefined ? selected : select.value;
            select.replaceChildren();
            if (keepAll) {
                const all = document.createElement("option");
                all.value = "";
                all.textContent = "All";
                select.appendChild(all);
            }
            list.forEach(function (year) {
                const option = document.createElement("option");
                option.value = String(year);
                option.textContent = String(year);
                select.appendChild(option);
            });
            select.value = list.map(String).includes(previous) || (keepAll && previous === "") ? previous : (keepAll ? "" : String(now));
        }

        function currentPeriod() {
            const now = new Date();
            return now.getFullYear() + "-" + String(now.getMonth() + 1).padStart(2, "0");
        }

        function todayISO() {
            const now = new Date();
            return currentPeriod() + "-" + String(now.getDate()).padStart(2, "0");
        }

        // ------------------------------------------
        // Display helpers
        // ------------------------------------------

        function peso(value) {
            return "₱" + (Number(value) || 0).toLocaleString("en-PH", {
                minimumFractionDigits: 2,
                maximumFractionDigits: 2
            });
        }

        function formatDate(iso) {
            if (!iso) return "Not recorded";

            const date = new Date(iso + "T00:00:00");

            if (Number.isNaN(date.getTime())) return iso;

            return date.toLocaleDateString("en-PH", {
                year: "numeric",
                month: "short",
                day: "numeric"
            });
        }

        function makeCell(value) {
            const cell = document.createElement("td");
            cell.textContent = value;
            return cell;
        }

        function makeActionButton(kind, label, iconFile) {
            const button = document.createElement("button");
            const image = document.createElement("img");

            button.type = "button";
            button.className = "action-btn " + kind;
            button.dataset.action = kind;
            button.title = label;
            button.setAttribute("aria-label", label);

            image.src = "Images/Icons/" + iconFile;
            image.alt = "";

            button.appendChild(image);
            return button;
        }

        function findBill(id) {
            return bills.find(function (bill) { return String(bill.id) === String(id); }) || null;
        }

        // ------------------------------------------
        // Load from the server
        // ------------------------------------------

        async function loadBills() {
            if (!api) {
                loadError = "The API file did not load. Check that shared/valcity_api.js is in the project.";
                renderBilling();
                return;
            }

            const result = await api.billing.list();

            if (result.ok) {
                bills = result.data;
                loaded = true;
                loadError = "";
                fillYearSelect(filterYear, bills.map(function (bill) { return Number(bill.period.slice(0, 4)); }), true);
            } else if (result.status === 401 || result.status === 403) {
                window.location.replace("index.html");
                return;
            } else {
                loadError = result.message || "The bills could not be loaded.";
            }

            renderBilling();
        }

        // ------------------------------------------
        // Table
        // ------------------------------------------

        function visibleBills() {
            const query = searchBilling ? searchBilling.value.toLowerCase().trim() : "";
            const month = filterMonth ? filterMonth.value : "";
            const year = filterYear ? filterYear.value : "";
            const status = filterStatus ? filterStatus.value : "all";

            return bills.filter(function (bill) {
                const billStatus = bill.status.toLowerCase();

                if (year && bill.period.slice(0, 4) !== year) return false;
                if (month && bill.period.slice(5, 7) !== month) return false;
                if (status !== "all" && billStatus !== status) return false;

                return [
                    bill.code,
                    bill.tenantName,
                    bill.stallNo,
                    monthLabel(bill.period),
                    statusLabel(bill.status)
                ].join(" ").toLowerCase().includes(query);
            });
        }

        function renderTotals(shown) {
            if (!billingTotals) return;

            let billed = 0;
            let collected = 0;

            shown.forEach(function (bill) {
                billed += bill.amount;
                if (bill.status === "Paid") collected += bill.amount;
            });

            billingTotals.replaceChildren();

            [
                ["Billed", billed],
                ["Collected", collected],
                ["Outstanding", billed - collected]
            ].forEach(function (pair) {
                const item = document.createElement("span");
                const label = document.createElement("span");
                const value = document.createElement("strong");

                item.className = "bill-total";
                label.textContent = pair[0] + " ";
                value.textContent = peso(pair[1]);

                item.append(label, value);
                billingTotals.appendChild(item);
            });
        }

        function messageRow(text) {
            const row = document.createElement("tr");
            const cell = makeCell(text);

            cell.colSpan = 9;
            cell.className = "bill-empty";
            row.appendChild(cell);
            return row;
        }

        function renderBilling() {
            billingTableBody.replaceChildren();

            if (!loaded) {
                billingTableBody.appendChild(messageRow(loadError || "Loading bills..."));
                if (billingEntries) billingEntries.textContent = "";
                if (billingTotals) billingTotals.replaceChildren();
                return;
            }

            const shown = visibleBills();

            if (shown.length === 0) {
                billingTableBody.appendChild(messageRow(
                    bills.length === 0
                        ? "No bills yet. Select Generate Billing to bill every tenant with a contract, or Create Bill to add one."
                        : "No bills match your search or filters."
                ));
            }

            shown.forEach(function (bill) {
                const row = document.createElement("tr");
                const status = bill.status;

                row.dataset.billingId = bill.id;

                row.appendChild(makeCell(bill.code));
                row.appendChild(makeCell(bill.tenantName));
                row.appendChild(makeCell(bill.stallNo || "None"));
                row.appendChild(makeCell(monthLabel(bill.period)));
                row.appendChild(makeCell(formatDate(bill.dueDate)));
                row.appendChild(makeCell(peso(bill.amount)));

                const statusCell = document.createElement("td");
                const badge = document.createElement("span");
                badge.className = "bill-badge " + status.toLowerCase();
                badge.textContent = statusLabel(status);
                statusCell.appendChild(badge);
                row.appendChild(statusCell);

                const orCell = makeCell(bill.orNumber || "—");
                orCell.className = "bill-or";
                row.appendChild(orCell);

                const actionsCell = document.createElement("td");
                const actions = document.createElement("div");
                actions.className = "action-buttons";

                if (status !== "Paid") {
                    actions.appendChild(makeActionButton("pay", "Record payment for " + bill.code, "check.png"));
                } else {
                    actions.appendChild(makeActionButton("receipt", "Print receipt for " + bill.code, "reports.png"));
                }

                actions.appendChild(makeActionButton("view", "View " + bill.code, "view.png"));
                actions.appendChild(makeActionButton("edit", "Edit " + bill.code, "edit.png"));

                // A paid bill is a cash record and can never be deleted, so it gets no Delete button.
                if (bill.stored !== "Paid") {
                    actions.appendChild(makeActionButton("delete", "Delete " + bill.code, "delete.png"));
                }

                actionsCell.appendChild(actions);
                row.appendChild(actionsCell);

                billingTableBody.appendChild(row);
            });

            if (billingEntries) {
                billingEntries.textContent =
                    "Showing " + shown.length + " of " + bills.length +
                    (bills.length === 1 ? " bill" : " bills");
            }

            renderTotals(shown);
        }

        [searchBilling, filterMonth, filterYear, filterStatus].forEach(function (control) {
            if (!control) return;
            control.addEventListener(control === searchBilling ? "input" : "change", renderBilling);
        });

        // ------------------------------------------
        // Create bill
        // ------------------------------------------

        let tenantChoices = [];

        async function fillTenantOptions() {
            const result = await api.tenants.list();

            tenantChoices = result.ok
                ? result.data.filter(function (tenant) { return tenant.status === "Active"; })
                : [];

            tenantSelect.replaceChildren();

            const first = document.createElement("option");
            first.value = "";
            first.textContent = tenantChoices.length ? "Select tenant" : "No tenants yet";
            tenantSelect.appendChild(first);

            tenantChoices.forEach(function (tenant) {
                const option = document.createElement("option");
                option.value = tenant.id;
                option.textContent = tenant.fullName + (tenant.stallNo ? " (" + tenant.stallNo + ")" : "");
                tenantSelect.appendChild(option);
            });

            if (!tenantChoices.length) {
                createBillingHint.textContent =
                    "Add a renter under Users Management first. Renters become tenants automatically.";
            }
        }

        // Keeps the stall, suggested rent and the duplicate warning in step
        // with whichever tenant and month are chosen.
        async function refreshCreateForm() {
            const tenantId = tenantSelect.value;
            const period = billingMonth.value;
            const token = ++suggestToken;

            if (!tenantId || !period) {
                stallInput.value = "";
                createBillingHint.textContent = tenantChoices.length ? "" : createBillingHint.textContent;
                return;
            }

            const result = await api.billing.suggest(tenantId, period);

            if (token !== suggestToken) return;

            if (!result.ok) {
                createBillingHint.textContent = result.message;
                return;
            }

            const info = result.data;
            const tenant = tenantChoices.find(function (item) { return String(item.id) === String(tenantId); });

            stallInput.value = info.stallNo || "";

            if (!amountTouched) {
                amountDue.value = info.rent > 0 ? info.rent : "";
            }

            createBillingHint.textContent = info.billed
                ? (tenant ? tenant.fullName : "This tenant") + " already has a bill for " + monthLabel(period) + "."
                : (!info.stallNo ? "This tenant has no stall yet. The bill will have no stall number." : "");
        }

        const openCreateButton = document.getElementById("openBillingModal");

        if (openCreateButton) {
            openCreateButton.addEventListener("click", async function () {
                createBillingForm.reset();
                createBillingHint.textContent = "";
                const createOrField = document.getElementById("createOrField");
                if (createOrField) createOrField.style.display = "none";

                billingMonth.value = currentPeriod();
                amountTouched = false;

                await fillTenantOptions();
                openModal(billingModal);
                tenantSelect.focus();
            });
        }

        tenantSelect.addEventListener("change", function () {
            amountTouched = false;
            refreshCreateForm();
        });

        billingMonth.addEventListener("change", refreshCreateForm);

        amountDue.addEventListener("input", function () {
            amountTouched = true;
        });

        // The receipt number only applies when the new bill is created already paid.
        paymentStatus.addEventListener("change", function () {
            const orField = document.getElementById("createOrField");
            if (orField) orField.style.display = paymentStatus.value === "Paid" ? "" : "none";
        });

        createBillingForm.addEventListener("submit", async function (event) {
            event.preventDefault();

            if (busy) return;

            if (!tenantSelect.value) {
                notify("Tenant needed", "Choose the tenant to bill.");
                return;
            }

            if (!billingMonth.value) {
                notify("Month needed", "Choose the billing month.");
                return;
            }

            if (amountDue.value === "" || !(Number(amountDue.value) > 0)) {
                notify("Amount needed", "Enter a billing amount greater than 0.");
                return;
            }

            const createFields = {
                tenantId: Number(tenantSelect.value),
                period: billingMonth.value,
                amount: Number(amountDue.value),
                status: paymentStatus.value
            };

            if (paymentStatus.value === "Paid") {
                const createOr = document.getElementById("createBillingOr").value.trim();
                if (createOr) createFields.orNumber = createOr;
            }

            busy = true;
            const result = await api.billing.create(createFields);
            busy = false;

            if (!result.ok) {
                notify("Bill not saved", result.message, "error");
                return;
            }

            closeModal(billingModal);
            filterMonth.value = result.data.period;
            await loadBills();

            notify(
                "Bill Created",
                result.data.code + " was created for " + result.data.tenantName +
                " for " + monthLabel(result.data.period) + ".",
                "success"
            );
        });

        // ------------------------------------------
        // Generate a month's bills
        // ------------------------------------------

        const openGenerateButton = document.getElementById("openGenerateModal");
        const generateMonth = document.getElementById("generateMonth");

        if (openGenerateButton) {
            openGenerateButton.addEventListener("click", function () {
                generateMonth.value = currentPeriod();
                openModal(generateBillingModal);
                generateMonth.focus();
            });
        }

        generateBillingForm.addEventListener("submit", async function (event) {
            event.preventDefault();

            if (busy) return;

            const period = generateMonth.value;

            if (!period) {
                notify("Month needed", "Choose the month to generate bills for.");
                return;
            }

            busy = true;
            const result = await api.billing.generate(period);
            busy = false;

            if (!result.ok) {
                notify("Bills not generated", result.message, "error");
                return;
            }

            closeModal(generateBillingModal);
            filterMonth.value = period;
            await loadBills();

            const created = result.data.created;
            const skipped = result.data.skipped;
            const label = monthLabel(period);
            const parts = [];

            if (created.length) {
                parts.push(
                    "Created " + created.length +
                    (created.length === 1 ? " bill" : " bills") + " for " + label + "."
                );
            }

            if (skipped.length) {
                parts.push(
                    skipped.length +
                    (skipped.length === 1 ? " tenant was" : " tenants were") +
                    " skipped because they already have a bill."
                );
            }

            if (!created.length && !skipped.length) {
                parts.push(
                    "No contract covers " + label + ". Create contracts under Lease / Contract first."
                );
            }

            notify(
                created.length ? "Bills Generated" : "Nothing to Generate",
                parts.join(" "),
                created.length ? "success" : "warning"
            );
        });

        // ------------------------------------------
        // View
        // ------------------------------------------

        function setValue(id, value) {
            const field = document.getElementById(id);
            if (field) field.value = value;
        }

        function viewBilling(bill) {
            setValue("viewBillingId", bill.code);
            setValue("viewTenantName", bill.tenantName);
            setValue("viewStallNumber", bill.stallNo || "None");
            setValue("viewBillingMonth", monthLabel(bill.period));
            setValue("viewBillingDue", formatDate(bill.dueDate));
            setValue("viewBillingAmount", peso(bill.amount));
            setValue("viewBillingStatus", statusLabel(bill.status));
            setValue("viewBillingPaid", bill.paidDate ? formatDate(bill.paidDate) : "Not paid yet");
            setValue("viewBillingOr", bill.orNumber || (bill.stored === "Paid" ? "None recorded" : "Not paid yet"));

            openModal(viewBillingModal);
        }

        // ------------------------------------------
        // Edit
        // ------------------------------------------

        function syncPaidField() {
            if (editPaidField) {
                editPaidField.style.display = editStatus.value === "Paid" ? "" : "none";
            }
            const orField = document.getElementById("editOrField");
            if (orField) orField.style.display = editStatus.value === "Paid" ? "" : "none";
        }

        editStatus.addEventListener("change", function () {
            syncPaidField();

            if (editStatus.value === "Paid" && !document.getElementById("editBillingPaid").value) {
                setValue("editBillingPaid", todayISO());
            }
        });

        function editBilling(bill) {
            setValue("editBillingId", bill.id);
            setValue("editTenantName", bill.tenantName);
            setValue("editStallNumber", bill.stallNo || "None");
            setValue("editBillingMonth", bill.period);
            setValue("editBillingDue", bill.dueDate);
            setValue("editBillingAmount", bill.amount);
            setValue("editBillingStatus", bill.stored === "Paid" ? "Paid" : "Unpaid");
            setValue("editBillingPaid", bill.paidDate || "");

            // A paid bill is a cash record: only the payment date can be corrected here.
            const isPaid = bill.stored === "Paid";
            ["editBillingMonth", "editBillingDue", "editBillingAmount", "editBillingStatus"].forEach(function (id) {
                const field = document.getElementById(id);
                if (field) field.disabled = isPaid;
            });
            const lockHint = document.getElementById("editBillingLockHint");
            if (lockHint) {
                lockHint.textContent = isPaid
                    ? "This bill is paid" + (bill.orNumber ? " (OR# " + bill.orNumber + ")" : "") +
                      ". Its month, due date and amount are locked."
                    : "";
            }
            // The receipt number can be corrected on a paid bill (a typo in the OR number).
            setValue("editBillingOr", bill.orNumber || "");
            const voidField = document.getElementById("editVoidField");
            if (voidField) voidField.style.display = isPaid ? "" : "none";
            setValue("editVoidReason", "");

            syncPaidField();
            openModal(editBillingModal);
        }

        const editVoidBtn = document.getElementById("editVoidBtn");
        if (editVoidBtn) {
            editVoidBtn.addEventListener("click", async function () {
                if (busy) return;

                const reason = document.getElementById("editVoidReason").value.trim();
                if (reason.length < 5) {
                    notify("Reason needed", "Type why this payment is being voided (at least 5 characters). The reason is kept in the audit log.");
                    return;
                }

                busy = true;
                const result = await api.billing.voidPayment(document.getElementById("editBillingId").value, reason);
                busy = false;

                if (!result.ok) {
                    notify("Payment not voided", result.message, "error");
                    await loadBills();
                    return;
                }

                closeModal(editBillingModal);
                await loadBills();
                notify("Payment Voided", result.data.code + " is unpaid again. The old payment and your reason are kept in the audit log.", "success");
            });
        }

        editBillingForm.addEventListener("submit", async function (event) {
            event.preventDefault();

            if (busy) return;

            const amount = document.getElementById("editBillingAmount").value;
            const period = document.getElementById("editBillingMonth").value;

            if (!period) {
                notify("Month needed", "Choose the billing month.");
                return;
            }

            if (amount === "" || !(Number(amount) > 0)) {
                notify("Amount needed", "Enter a billing amount greater than 0.");
                return;
            }

            const fields = {
                period: period,
                dueDate: document.getElementById("editBillingDue").value,
                amount: Number(amount),
                status: editStatus.value
            };

            if (editStatus.value === "Paid") {
                fields.paidDate = document.getElementById("editBillingPaid").value;
                fields.orNumber = document.getElementById("editBillingOr").value.trim();
            }

            busy = true;
            const result = await api.billing.update(document.getElementById("editBillingId").value, fields);
            busy = false;

            if (!result.ok) {
                notify("Bill not updated", result.message, "error");
                return;
            }

            closeModal(editBillingModal);
            await loadBills();
            notify("Bill Updated", result.data.code + " was updated.", "success");
        });

        // ------------------------------------------
        // Mark paid and delete
        // ------------------------------------------

        // Opens the Record Payment dialog: OR number, payment date and an explicit confirm.
        function payBilling(bill) {
            if (busy) return;

            window.ValcityPayDialog.open(bill, async function (paid) {
                await loadBills();

                if (paid) {
                    showMessage(
                        "Payment Recorded",
                        paid.code + " for " + paid.tenantName + " (" + monthLabel(paid.period) + ") was paid on " +
                        formatDate(paid.paidDate) + (paid.orNumber ? ", OR# " + paid.orNumber : "") +
                        ". Press OK to print the receipt, or Cancel to skip.",
                        "success",
                        function () { if (window.ValcityPrint) window.ValcityPrint.receipt(paid); },
                        true
                    );
                } else {
                    notify("Bill already paid", bill.code + " was already paid or changed by someone else. The list has been reloaded.", "warning");
                }
            });
        }

        function askDelete(bill) {
            selectedDeleteId = bill.id;

            document.getElementById("deleteBillingText").textContent =
                "Delete " + bill.code + " for " + bill.tenantName + " (" +
                monthLabel(bill.period) + ", " + peso(bill.amount) +
                ")? This cannot be undone.";

            openModal(deleteBillingModal);
        }

        document.getElementById("deleteBillingConfirm").addEventListener("click", async function () {
            if (!selectedDeleteId || busy) return;

            const bill = findBill(selectedDeleteId);
            const id = selectedDeleteId;

            selectedDeleteId = null;
            closeModal(deleteBillingModal);

            busy = true;
            const result = await api.billing.remove(id);
            busy = false;

            if (!result.ok) {
                notify("Bill not deleted", result.message, "error");
                loadBills();
                return;
            }

            await loadBills();
            notify("Bill Deleted", (bill ? bill.code : "The bill") + " was deleted.", "success");
        });

        // ------------------------------------------
        // Row actions
        // ------------------------------------------

        billingTableBody.addEventListener("click", function (event) {
            const button = event.target.closest("button.action-btn");
            if (!button) return;

            const row = button.closest("tr");
            const bill = row ? findBill(row.dataset.billingId) : null;

            if (!bill) return;

            if (button.classList.contains("pay")) payBilling(bill);
            else if (button.classList.contains("receipt")) { if (window.ValcityPrint) window.ValcityPrint.receipt(bill); }
            else if (button.classList.contains("view")) viewBilling(bill);
            else if (button.classList.contains("edit")) editBilling(bill);
            else if (button.classList.contains("delete")) askDelete(bill);
        });

        // ------------------------------------------
        // Payment history: every payment, by the month and year it was paid
        // ------------------------------------------

        const paymentHistoryModal = document.getElementById("paymentHistoryModal");
        const phBody = document.getElementById("phBody");
        const phTotals = document.getElementById("phTotals");
        const phSearch = document.getElementById("phSearch");
        const phMonth = document.getElementById("phMonth");
        const phYear = document.getElementById("phYear");
        let phToken = 0;

        function phMessage(text) {
            phBody.replaceChildren();
            const row = document.createElement("tr");
            const cell = makeCell(text);
            cell.colSpan = 7;
            cell.className = "bill-empty";
            row.appendChild(cell);
            phBody.appendChild(row);
        }

        async function loadPaymentHistory() {
            if (!api || !phBody) return;
            const token = ++phToken;
            phMessage("Loading payments...");
            const result = await api.billing.payments({ year: phYear.value, month: phMonth.value, q: phSearch.value.trim() });
            if (token !== phToken) return;
            if (!result.ok) {
                phMessage(result.message || "The payments could not be loaded.");
                phTotals.replaceChildren();
                return;
            }
            const rows = result.data;
            phBody.replaceChildren();
            if (rows.length === 0) phMessage("No payments match these filters.");
            rows.forEach(function (bill) {
                const tr = document.createElement("tr");
                [formatDate(bill.paidDate), bill.orNumber || "—", bill.tenantName, bill.stallNo || "None", monthLabel(bill.period), peso(bill.amount)]
                    .forEach(function (value) { tr.appendChild(makeCell(value)); });
                const cell = document.createElement("td");
                const print = document.createElement("button");
                print.type = "button";
                print.className = "bill-secondary-btn";
                print.textContent = "Print";
                print.addEventListener("click", function () { if (window.ValcityPrint) window.ValcityPrint.receipt(bill); });
                cell.appendChild(print);
                tr.appendChild(cell);
                phBody.appendChild(tr);
            });
            phTotals.textContent = rows.length + (rows.length === 1 ? " payment, " : " payments, ") +
                "total " + peso(result.meta && result.meta.amount !== undefined ? result.meta.amount : rows.reduce(function (s, b) { return s + b.amount; }, 0));
        }

        const openPaymentHistory = document.getElementById("openPaymentHistory");
        if (openPaymentHistory && paymentHistoryModal) {
            openPaymentHistory.addEventListener("click", function () {
                const years = bills.filter(function (b) { return b.paidDate; }).map(function (b) { return Number(b.paidDate.slice(0, 4)); });
                fillYearSelect(phYear, years, true, "");
                openModal(paymentHistoryModal);
                loadPaymentHistory();
            });
            [phMonth, phYear].forEach(function (c) { c.addEventListener("change", loadPaymentHistory); });
            phSearch.addEventListener("input", loadPaymentHistory);
        }

        // A payment recorded on another device shows up when the tab comes back,
        // and every 30 seconds while it is open.
        document.addEventListener("visibilitychange", function () {
            if (!document.hidden && !busy) loadBills();
        });

        setInterval(function () {
            if (!document.hidden && !busy) loadBills();
        }, 30000);

        document.addEventListener("keydown", function (event) {
            if (event.key !== "Escape") return;

            [billingModal, generateBillingModal, viewBillingModal, editBillingModal, deleteBillingModal, paymentHistoryModal]
                .forEach(closeModal);
        });

        renderBilling();
        loadBills();
    })();

    // ==========================================
    // CLOSE MODALS (Billing page only)
    // closeModal() hides with an inline "display: none", which would keep the Add Stall
    // window shut for good if it ran on the Stall Management page.
    // ==========================================
    if (billingTableBody) {
        document.querySelectorAll(".stall-modal-close").forEach(button => {
            button.addEventListener("click", function () {
                closeModal(button.closest(".stall-modal-overlay"));
            });
        });

        document.querySelectorAll(".stall-btn-cancel").forEach(button => {
            button.addEventListener("click", function () {
                closeModal(button.closest(".stall-modal-overlay"));
            });
        });

        // Close when clicking outside the modal card
        document.querySelectorAll(".stall-modal-overlay").forEach(overlay => {
            overlay.addEventListener("click", function (event) {
                if (event.target === overlay) {
                    closeModal(overlay);
                }
            });
        });
    }

    // The sidebar and hamburger are handled once, near the top of this file.

    // Date and time are handled once, near the top of this file.

    // Logout is handled once, near the top of this file.

    // ==========================================
    // INITIALIZE
    // ==========================================
    // Nothing to hide here: the stylesheet already keeps every modal
    // overlay closed until a page opens it. An inline "display: none"
    // set from here would beat the ".show" class that the Stall
    // Management modal and the message boxes use, so the Add Stall
    // button would appear to do nothing.
});




/* ==========================================
   ADMIN SCRIPT - USERS MANAGEMENT
   Valencia City Public Market
========================================== */

document.addEventListener("DOMContentLoaded", function () {

    // ==========================================
    // USERS MANAGEMENT  (Staff and Renter accounts)
    // Accounts live in the MySQL database and are
    // read and changed through the PHP API. They can
    // sign in to the Staff and Renter portals. The
    // Admin account is built in and is not managed here.
    // ==========================================

    const api = window.ValcityAPI;

    // The list from the server. Search, tabs and counts work on this copy.
    let usersCache = [];
    let usersLoaded = false;
    let usersError = "";
    let saving = false;

    const userSearch = document.getElementById("userSearch");
    const userTableBody = document.getElementById("userTableBody");
    const userEntries = document.getElementById("userEntries");
    const userTabs = document.getElementById("userTabs");
    const pendingCount = document.getElementById("pendingCount");

    const addUserBtn = document.getElementById("addUserBtn");
    const userForm = document.getElementById("userForm");
    const userModalTitle = document.getElementById("userModalTitle");
    const userSaveBtn = document.getElementById("userSaveBtn");
    const userFormHint = document.getElementById("userFormHint");

    const umFormModal = document.getElementById("umFormModal");
    const umViewModal = document.getElementById("umViewModal");
    const umDeleteModal = document.getElementById("umDeleteModal");
    const umNoticeModal = document.getElementById("umNoticeModal");

    const fieldFullName = document.getElementById("userFullName");
    const fieldUsername = document.getElementById("userUsername");
    const fieldPassword = document.getElementById("userPassword");
    const fieldEmail = document.getElementById("userEmail");
    const fieldMobile = document.getElementById("userMobile");
    const fieldRole = document.getElementById("userRole");
    const fieldStatus = document.getElementById("userStatus");

    let selectedRole = "all";
    let editingUserId = null;
    let pendingDeleteId = null;
    let noticeCallback = null;
    let lastFocused = null;

    // ------------------------------------------
    // Modal helpers
    // ------------------------------------------

    function openModal(modal) {
        if (!modal) return;
        lastFocused = document.activeElement;
        modal.classList.add("show");
        modal.setAttribute("aria-hidden", "false");
    }

    function closeModal(modal) {
        if (!modal) return;
        modal.classList.remove("show");
        modal.setAttribute("aria-hidden", "true");

        if (lastFocused && typeof lastFocused.focus === "function") {
            lastFocused.focus();
        }
    }

    function showNotice(title, message, callback) {
        if (!umNoticeModal) {
            alert(title + "\n\n" + message);
            return;
        }

        document.getElementById("umNoticeTitle").textContent = title;
        document.getElementById("umNoticeText").textContent = message;
        noticeCallback = typeof callback === "function" ? callback : null;

        openModal(umNoticeModal);

        const okButton = document.getElementById("umNoticeOk");
        if (okButton) okButton.focus();
    }

    function closeNotice() {
        closeModal(umNoticeModal);

        if (noticeCallback) {
            const callback = noticeCallback;
            noticeCallback = null;
            callback();
        }
    }

    // Wire every modal's close controls and backdrop.
    function bindModalClose(modal, closeIds, onClose) {
        if (!modal) return;

        closeIds.forEach(function (id) {
            const control = document.getElementById(id);
            if (control) control.addEventListener("click", onClose);
        });

        modal.addEventListener("click", function (event) {
            if (event.target === modal) onClose();
        });
    }

    function closeUserForm() {
        closeModal(umFormModal);
        if (userForm) userForm.reset();
        editingUserId = null;
    }

    function closeDelete() {
        closeModal(umDeleteModal);
        pendingDeleteId = null;
    }

    bindModalClose(umFormModal, ["userModalClose", "userModalCancel"], closeUserForm);
    bindModalClose(umViewModal, ["umViewClose", "umViewDone"], function () { closeModal(umViewModal); });
    bindModalClose(umDeleteModal, ["umDeleteClose", "umDeleteCancel"], closeDelete);
    bindModalClose(umNoticeModal, ["umNoticeClose", "umNoticeOk"], closeNotice);

    document.addEventListener("keydown", function (event) {
        if (event.key !== "Escape") return;

        if (umNoticeModal && umNoticeModal.classList.contains("show")) return closeNotice();
        if (umDeleteModal && umDeleteModal.classList.contains("show")) return closeDelete();
        if (umViewModal && umViewModal.classList.contains("show")) return closeModal(umViewModal);
        if (umFormModal && umFormModal.classList.contains("show")) return closeUserForm();
    });

    // ------------------------------------------
    // Display helpers
    // ------------------------------------------

    function roleLabel(role) {
        return role === "admin" ? "Admin" : role === "staff" ? "Staff" : role === "renter" ? "Renter" : String(role || "");
    }

    function shortUserId(user) {
        return "USR-" + String(user.id).padStart(4, "0");
    }

    function statusClass(status) {
        if (status === "Active") return "um-badge um-active";
        if (status === "Pending") return "um-badge um-pending";
        return "um-badge um-inactive";
    }

    function formatDate(iso) {
        const date = new Date(iso);

        if (!iso || Number.isNaN(date.getTime())) return "Not recorded";

        return date.toLocaleDateString("en-PH", {
            year: "numeric",
            month: "long",
            day: "numeric"
        });
    }

    function makeCell(value) {
        const cell = document.createElement("td");
        cell.textContent = value;
        return cell;
    }

    function makeIconButton(kind, label, iconFile, onClick) {
        const button = document.createElement("button");
        const icon = document.createElement("img");

        button.type = "button";
        button.className = "um-icon-btn " + kind;
        button.title = label;
        button.setAttribute("aria-label", label);

        icon.src = "Images/Icons/" + iconFile;
        icon.alt = "";

        button.appendChild(icon);
        button.addEventListener("click", onClick);

        return button;
    }

    // ------------------------------------------
    // Load from the server
    // ------------------------------------------

    function findUser(id) {
        return usersCache.find(function (user) { return String(user.id) === String(id); }) || null;
    }

    async function loadUsers() {
        if (!api) return renderUsers();

        const result = await api.users.list();

        if (result.ok) {
            usersCache = result.data;
            usersLoaded = true;
            usersError = "";
        } else if (result.status === 401 || result.status === 403) {
            window.location.replace("index.html");
            return;
        } else {
            usersError = result.message || "The users could not be loaded.";
        }

        renderUsers();
    }

    // ------------------------------------------
    // Render the table
    // ------------------------------------------

    function matchesTab(user) {
        if (selectedRole === "all") return true;
        if (selectedRole === "pending") return user.status === "Pending";
        return user.role === selectedRole;
    }

    function renderUsers() {
        if (!userTableBody) return;

        if (!api || usersError || !usersLoaded) {
            const row = document.createElement("tr");
            const cell = makeCell(
                !api ? "The API file did not load. Check that shared/valcity_api.js is in the project."
                    : usersError ? usersError
                        : "Loading users..."
            );

            cell.colSpan = 7;
            cell.className = "um-empty";
            row.appendChild(cell);
            userTableBody.replaceChildren(row);

            if (userEntries) userEntries.textContent = "";
            return;
        }

        const allUsers = usersCache;
        const query = userSearch ? userSearch.value.toLowerCase().trim() : "";

        const waiting = allUsers.filter(function (user) {
            return user.status === "Pending";
        }).length;

        if (pendingCount) {
            pendingCount.textContent = String(waiting);
            pendingCount.hidden = waiting === 0;
        }

        const visible = allUsers.filter(function (user) {
            const haystack = [
                shortUserId(user),
                user.fullName,
                user.username,
                user.email,
                roleLabel(user.role),
                user.status
            ].join(" ").toLowerCase();

            return matchesTab(user) && haystack.includes(query);
        });

        userTableBody.replaceChildren();

        if (visible.length === 0) {
            const row = document.createElement("tr");
            const cell = makeCell(
                allUsers.length === 0
                    ? "No users yet. Select Add User to create a staff or renter account."
                    : selectedRole === "pending" && !query
                        ? "No accounts are waiting for approval."
                        : "No users match your search."
            );

            cell.colSpan = 7;
            cell.className = "um-empty";
            row.appendChild(cell);
            userTableBody.appendChild(row);
        }

        visible.forEach(function (user) {
            const row = document.createElement("tr");

            row.appendChild(makeCell(shortUserId(user)));
            row.appendChild(makeCell(user.fullName));
            row.appendChild(makeCell(user.username));
            row.appendChild(makeCell(user.email || "Not provided"));
            row.appendChild(makeCell(roleLabel(user.role)));

            const statusCell = document.createElement("td");
            const badge = document.createElement("span");
            badge.className = statusClass(user.status);
            badge.textContent = user.status;
            statusCell.appendChild(badge);
            row.appendChild(statusCell);

            const actionCell = document.createElement("td");
            const actions = document.createElement("div");
            actions.className = "um-actions";

            if (user.status === "Pending") {
                actions.appendChild(makeIconButton(
                    "approve",
                    "Approve " + user.fullName,
                    "check.png",
                    function () { approveUser(user.id); }
                ));
            }

            actions.appendChild(makeIconButton(
                "view",
                "View " + user.fullName,
                "view.png",
                function () { openViewModal(user.id); }
            ));

            actions.appendChild(makeIconButton(
                "edit",
                "Edit " + user.fullName,
                "edit.png",
                function () { openUserModal(user.id); }
            ));

            actions.appendChild(makeIconButton(
                "reset",
                "Reset password for " + user.fullName,
                "lock.png",
                function () { resetPassword(user.id); }
            ));

            actions.appendChild(makeIconButton(
                "delete",
                "Delete " + user.fullName,
                "delete.png",
                function () { openDeleteModal(user.id); }
            ));

            actionCell.appendChild(actions);
            row.appendChild(actionCell);

            userTableBody.appendChild(row);
        });

        if (userEntries) {
            userEntries.textContent =
                "Showing " + visible.length + " of " + allUsers.length +
                (allUsers.length === 1 ? " user" : " users");
        }
    }

    // ------------------------------------------
    // Add / edit
    // ------------------------------------------

    function updateFormHint() {
        if (!userFormHint || !fieldRole) return;

        if (editingUserId !== null) {
            userFormHint.textContent = "Leave the password blank to keep the current one.";
        } else if (fieldRole.value === "renter") {
            userFormHint.textContent =
                "A tenant record is created and linked to this account, so billing can be tracked by month.";
        } else if (fieldRole.value === "staff") {
            userFormHint.textContent = "Staff sign in to the Staff portal.";
        } else if (fieldRole.value === "admin") {
            userFormHint.textContent = "Admins have full access to every module, including user management.";
        } else {
            userFormHint.textContent = "";
        }
    }

    // Reset Password: the admin types a new password, or leaves it blank for a temporary one.
    // Either way the person must choose their own password at the next sign-in.
    async function resetPassword(userId) {
        const user = findUser(userId);
        if (!api || !user || !window.ValcityForm) return;

        const values = await window.ValcityForm.ask({
            title: "Reset password for " + user.fullName,
            text: "Leave the box empty to make a temporary password. " + user.fullName + " must choose a new password at the next sign-in.",
            confirmLabel: "Reset password",
            fields: [{ key: "password", label: "New password (optional, at least 8 characters)", type: "text", required: false }]
        });
        if (values === null) return;

        const result = await api.users.resetPassword(userId, values.password);
        if (!result.ok) {
            showNotice("Password not reset", result.message);
            return;
        }

        showNotice(
            "Password Reset",
            result.data.temporaryPassword
                ? "Temporary password for " + user.fullName + ": " + result.data.temporaryPassword + ". Write it down now; it is shown only once. They must change it when they sign in."
                : user.fullName + " must choose a new password at the next sign-in."
        );
    }

    function openUserModal(userId) {
        if (!api || !umFormModal || !userForm) return;

        const user = userId !== undefined ? findUser(userId) : null;

        userForm.reset();
        editingUserId = user ? user.id : null;

        if (userModalTitle) userModalTitle.textContent = user ? "Edit User" : "Add User";
        if (userSaveBtn) userSaveBtn.textContent = user ? "Save Changes" : "Save User";

        if (fieldPassword) {
            fieldPassword.placeholder = user ? "Leave blank to keep current" : "At least 8 characters";
        }

        if (user) {
            fieldFullName.value = user.fullName;
            fieldUsername.value = user.username;
            fieldEmail.value = user.email || "";
            fieldMobile.value = user.mobile || "";
            fieldRole.value = user.role;
            fieldStatus.value = user.status;
        }

        updateFormHint();
        openModal(umFormModal);
        fieldFullName.focus();
    }

    if (fieldRole) fieldRole.addEventListener("change", updateFormHint);

    if (addUserBtn) {
        addUserBtn.addEventListener("click", function (event) {
            event.preventDefault();
            openUserModal();
        });
    }

    function formProblem() {
        const emailPattern = /^[^\s@]+@[^\s@]+\.[^\s@]+$/;
        const mobilePattern = /^09\d{9}$/;
        const fullName = fieldFullName.value.trim();
        const email = fieldEmail.value.trim();
        const mobile = fieldMobile.value.trim();
        const password = fieldPassword.value;

        if (fullName.length < 2) return ["Full name needed", "Full name must be at least 2 characters.", fieldFullName];
        if (fieldUsername.value.trim().length < 4) return ["Username too short", "Use at least 4 characters for the username.", fieldUsername];

        if (editingUserId === null && !password) return ["Password needed", "Enter a password for the new account.", fieldPassword];
        if (password && password.length < 8) return ["Password too short", "Use at least 8 characters for the password.", fieldPassword];

        if (email !== "" && !emailPattern.test(email)) return ["Email not valid", "Enter an email address like name@example.com.", fieldEmail];
        if (mobile !== "" && !mobilePattern.test(mobile)) return ["Mobile not valid", "Mobile number must look like 09XXXXXXXXX.", fieldMobile];

        if (!fieldRole.value) return ["Role needed", "Choose Staff or Renter.", fieldRole];

        return null;
    }

    if (userForm) {
        userForm.addEventListener("submit", async function (event) {
            event.preventDefault();

            if (!api || saving) return;

            const problem = formProblem();

            if (problem) {
                showNotice(problem[0], problem[1], function () { problem[2].focus(); });
                return;
            }

            const data = {
                fullName: fieldFullName.value,
                username: fieldUsername.value,
                email: fieldEmail.value,
                mobile: fieldMobile.value,
                role: fieldRole.value,
                status: fieldStatus.value
            };

            const editing = editingUserId !== null;

            if (fieldPassword.value) data.password = fieldPassword.value;

            saving = true;
            if (userSaveBtn) userSaveBtn.disabled = true;

            const result = editing
                ? await api.users.update(editingUserId, data)
                : await api.users.create(data);

            saving = false;
            if (userSaveBtn) userSaveBtn.disabled = false;

            if (!result.ok) {
                showNotice("User not saved", result.message);
                return;
            }

            const saved = result.data;

            closeUserForm();
            await loadUsers();

            if (editing) {
                showNotice("User Updated", saved.fullName + " was updated.");
                return;
            }

            const portal = saved.role === "staff" ? "Staff" : "Renter";
            const when = saved.status === "Active"
                ? "They can sign in to the " + portal + " portal now."
                : saved.status === "Pending"
                    ? "They can sign in after you approve the account."
                    : "They cannot sign in while the account is inactive.";

            showNotice("User Added", saved.fullName + " was added as " + roleLabel(saved.role) + ". " + when);
        });
    }

    // ------------------------------------------
    // Approve
    // ------------------------------------------

    async function approveUser(userId) {
        if (!api) return;

        const result = await api.users.update(userId, { status: "Active" });

        if (!result.ok) {
            showNotice("Approval failed", result.message);
            return;
        }

        await loadUsers();
        showNotice(
            "User Approved",
            result.data.fullName + " can now sign in to the " + roleLabel(result.data.role) + " portal."
        );
    }

    // ------------------------------------------
    // View
    // ------------------------------------------

    function openViewModal(userId) {
        if (!api || !umViewModal) return;

        const user = findUser(userId);
        if (!user) return;

        const rows = [
            ["User ID", shortUserId(user)],
            ["Full Name", user.fullName],
            ["Username", user.username],
            ["Email Address", user.email || "Not provided"],
            ["Mobile Number", user.mobile || "Not provided"],
            ["Role", roleLabel(user.role)],
            ["Status", user.status],
            ["Created", formatDate(user.createdAt)],
            ["Last Sign-in", user.lastLoginAt ? formatDate(user.lastLoginAt) : "Never"]
        ];

        if (user.role === "renter") {
            rows.push(["Tenant Record", user.tenantId ? "Linked" : "Not linked"]);
            rows.push(["Stall", user.stall || "No stall assigned"]);
        }

        const list = document.getElementById("umViewList");
        list.replaceChildren();

        rows.forEach(function (pair) {
            const label = document.createElement("div");
            const value = document.createElement("div");

            label.className = "um-detail-label";
            value.className = "um-detail-value";
            label.textContent = pair[0];
            value.textContent = pair[1];

            list.append(label, value);
        });

        openModal(umViewModal);
        document.getElementById("umViewDone").focus();
    }

    // ------------------------------------------
    // Delete
    // ------------------------------------------

    function openDeleteModal(userId) {
        if (!api || !umDeleteModal) return;

        const user = findUser(userId);
        if (!user) return;

        pendingDeleteId = user.id;

        document.getElementById("umDeleteText").textContent =
            "Delete " + user.fullName + "? This cannot be undone. An account with billing, contract or stall records " +
            "cannot be deleted; set it to Inactive instead.";

        openModal(umDeleteModal);
        document.getElementById("umDeleteCancel").focus();
    }

    const deleteConfirmBtn = document.getElementById("umDeleteConfirm");

    if (deleteConfirmBtn) {
        deleteConfirmBtn.addEventListener("click", async function () {
            if (!api || pendingDeleteId === null) return;

            const user = findUser(pendingDeleteId);
            const result = await api.users.remove(pendingDeleteId);

            closeDelete();

            if (!result.ok) {
                showNotice("User not deleted", result.message);
                return;
            }

            await loadUsers();
            showNotice("User Deleted", (user ? user.fullName : "The user") + " was removed.");
        });
    }

    // ------------------------------------------
    // Search, tabs and live updates
    // ------------------------------------------

    if (userSearch) {
        userSearch.addEventListener("input", renderUsers);
    }

    if (userTabs) {
        userTabs.addEventListener("click", function (event) {
            const button = event.target.closest(".um-tab");

            if (!button) return;

            userTabs.querySelectorAll(".um-tab").forEach(function (tab) {
                tab.classList.remove("active");
            });

            button.classList.add("active");
            selectedRole = button.dataset.role || "all";

            renderUsers();
        });
    }

    // A renter who registers on another device shows up without a manual refresh:
    // reload when the tab comes back into view, and every 30 seconds while it is open.
    if (api && userTableBody) {
        loadUsers();

        document.addEventListener("visibilitychange", function () {
            if (!document.hidden) loadUsers();
        });

        setInterval(function () {
            if (!document.hidden && !saving) loadUsers();
        }, 30000);
    }


    // Initial table display
    renderUsers();

});


// =====================================================
// ADMIN DASHBOARD: numbers come from the server (MySQL)
// =====================================================

(function initializeDashboardNumbers() {
    const api = window.ValcityAPI;
    const activities = document.getElementById("recentActivities");

    // Run only on the Admin dashboard
    if (!api || !activities || !document.getElementById("totalStalls")) return;

    const MONTHS = ["January", "February", "March", "April", "May", "June",
        "July", "August", "September", "October", "November", "December"];

    function setText(id, value) {
        const element = document.getElementById(id);
        if (element) element.textContent = value;
    }

    function escapeText(value) {
        return String(value ?? "").replace(/[&<>"']/g, function (char) {
            return {
                "&": "&amp;", "<": "&lt;", ">": "&gt;",
                '"': "&quot;", "'": "&#39;"
            }[char];
        });
    }

    function peso(value) {
        return "₱" + (Number(value) || 0).toLocaleString("en-PH", {
            minimumFractionDigits: 2,
            maximumFractionDigits: 2
        });
    }

    function monthLabel(period) {
        const parts = String(period || "").split("-");
        return parts.length === 2 ? MONTHS[Number(parts[1]) - 1] + " " + parts[0] : "";
    }

    function paidOn(iso) {
        const parts = String(iso || "").split("-");
        if (parts.length !== 3) return "";
        return MONTHS[Number(parts[1]) - 1].slice(0, 3) + " " + Number(parts[2]);
    }

    // Bar chart of the last 12 months, drawn as inline SVG (no library).
    function renderChart(months) {
        const host = document.getElementById("revenueChart");
        if (!host) return;
        const width = 720, height = 220, left = 8, bottom = 28, top = 22;
        const max = Math.max.apply(null, months.map(function (m) { return m.amount; }).concat([1]));
        const slot = (width - left * 2) / Math.max(months.length, 1);
        const barWidth = slot * 0.6;
        const bars = months.map(function (m, i) {
            const barHeight = Math.round((m.amount / max) * (height - top - bottom));
            const x = left + i * slot + (slot - barWidth) / 2;
            const y = height - bottom - barHeight;
            const parts = m.period.split("-");
            const name = MONTHS[Number(parts[1]) - 1].slice(0, 3);
            return '<g><title>' + escapeText(MONTHS[Number(parts[1]) - 1] + " " + parts[0] + ": " + peso(m.amount)) + '</title>' +
                '<rect x="' + x + '" y="' + y + '" width="' + barWidth + '" height="' + Math.max(barHeight, m.amount > 0 ? 2 : 0) + '" rx="3" fill="#d97c13"></rect>' +
                (m.amount > 0 ? '<text x="' + (x + barWidth / 2) + '" y="' + (y - 5) + '" text-anchor="middle" font-size="10" fill="#51483e">' + escapeText(Math.round(m.amount).toLocaleString("en-PH")) + '</text>' : '') +
                '<text x="' + (x + barWidth / 2) + '" y="' + (height - 10) + '" text-anchor="middle" font-size="11" fill="#6b6258">' + name + '</text></g>';
        }).join("");
        host.innerHTML = '<svg viewBox="0 0 ' + width + ' ' + height + '" width="100%" role="presentation">' +
            '<line x1="' + left + '" y1="' + (height - bottom) + '" x2="' + (width - left) + '" y2="' + (height - bottom) + '" stroke="#ddd"></line>' + bars + '</svg>';
    }

    function activityWhen(stamp) {
        const d = new Date(String(stamp).replace(" ", "T"));
        if (Number.isNaN(d.getTime())) return "";
        return d.toLocaleString("en-PH", { month: "short", day: "numeric", hour: "numeric", minute: "2-digit" });
    }

    function render(stats) {
        setText("totalStalls", stats.totalStalls);
        setText("vacantStalls", stats.vacantStalls);
        setText("occupiedStalls", stats.occupiedStalls);
        setText("overduePayments", stats.overdueBills);
        setText("totalTenants", stats.totalTenants);
        setText("unpaidBills", stats.unpaidBills);
        setText("pendingApplications", stats.pendingApplications);
        setText("monthCollected", peso(stats.monthCollected));
        renderChart(stats.revenueByMonth || []);

        setText("collectionsToday", peso(stats.collectionsToday));
        setText("revenueThisMonth", peso(stats.revenueThisMonth));
        setText("outstandingAmount", peso(stats.outstandingAmount));

        if (stats.outstandingAmount > 0) {
            setText(
                "outstandingNote",
                stats.overdueBills > 0
                    ? stats.overdueBills + " overdue, " + stats.pendingPayments + " still on time"
                    : stats.pendingPayments + " bills waiting for payment"
            );
        } else {
            setText("outstandingNote", "Nothing owed right now");
        }

        const feed = stats.recentActivities || [];

        if (feed.length === 0) {
            activities.innerHTML = `
                <div class="activity-item">
                    <span>Nothing has happened yet. Payments, approvals, applications and contracts show up here.</span>
                </div>`;
            return;
        }

        activities.innerHTML = feed.map(function (item) {
            return `
                <div class="activity-item">
                    <span class="activity-check">✓</span>
                    <span>${escapeText(item.text)} <small>${escapeText(activityWhen(item.at))}</small></span>
                </div>`;
        }).join("");
    }

    async function load() {
        const result = await api.dashboard.admin();

        if (result.ok) {
            render(result.data);
        } else if (result.status === 401 || result.status === 403) {
            window.location.replace("index.html");
        } else {
            activities.innerHTML = `
                <div class="activity-item">
                    <span>${escapeText(result.message || "The numbers could not be loaded.")}</span>
                </div>`;
        }
    }

    load();

    // Stay current: when the tab returns, and every 30 seconds while it is open.
    document.addEventListener("visibilitychange", function () {
        if (!document.hidden) load();
    });

    setInterval(function () {
        if (!document.hidden) load();
    }, 30000);
})();
