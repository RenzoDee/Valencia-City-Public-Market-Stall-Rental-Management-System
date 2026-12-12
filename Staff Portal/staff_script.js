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

  /* FALLBACK */

  if (!msgOverlay) {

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

if (
  currentPage ===
  "admin_dashboard.html"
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
  "staff_dashboard.html" ||
  currentPage ===
  "staff_workspace.html"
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
   STAFF DASHBOARD NUMBERS
   Read from the server (MySQL) through the PHP API.
========================================================= */

(function initializeStaffDashboardNumbers() {

  "use strict";

  const api = window.ValcityAPI;

  // Run only on the Staff dashboard
  if (!api || !document.getElementById("paymentsToday")) return;

  function peso(value) {
    return "₱ " + (Number(value) || 0).toLocaleString("en-PH", {
      minimumFractionDigits: 2,
      maximumFractionDigits: 2
    });
  }

  function setNumber(id, value) {
    const element = document.getElementById(id);
    if (element) element.textContent = String(value);
  }

  // The amount boxes also hold an arrow, so only the text in front of it changes.
  function setAmount(id, value) {
    const element = document.getElementById(id);
    if (!element) return;

    const first = element.firstChild;

    if (first && first.nodeType === Node.TEXT_NODE) {
      first.nodeValue = peso(value) + " ";
    } else {
      element.insertBefore(document.createTextNode(peso(value)), element.firstChild);
    }
  }

  async function load() {
    const result = await api.dashboard.staff();

    if (result.ok) {
      const stats = result.data;

      setNumber("paymentsToday", stats.paymentsToday);
      setNumber("pendingBills", stats.pendingPayments);
      setNumber("activeTenants", stats.activeTenants);
      setNumber("overdueBills", stats.overdueBills);

      setAmount("collectionsToday", stats.collectionsToday);
      setAmount("outstandingAmount", stats.outstandingAmount);
    } else if (result.status === 401 || result.status === 403) {
      window.location.replace("index.html");
    }
  }

  load();

  document.addEventListener("visibilitychange", function () {
    if (!document.hidden) load();
  });

  setInterval(function () {
    if (!document.hidden) load();
  }, 30000);

})();
