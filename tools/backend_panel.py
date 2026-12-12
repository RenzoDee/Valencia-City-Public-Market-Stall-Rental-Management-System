"""
Valencia City Public Market - Backend Panel

A small Windows control panel for running the system on this PC.
It drives the XAMPP install (Apache + MariaDB/MySQL + PHP) and shows:

  - whether Apache and MySQL are running, with Start / Stop buttons
  - whether http://localhost/valcity/ points at this project folder
  - whether the valcity_market database exists
  - whether the PHP API answers (once it is built in phase B0)
  - buttons that open each portal, phpMyAdmin and the logs

Start it with "Backend Panel.bat" in the project folder.

Settings can be changed in tools/backend_panel_settings.json (created
only if you pick a different XAMPP folder). Keys:
  xampp_dir, site_folder, db_name, db_user, db_password
"""

import json
import os
import queue
import re
import shutil
import socket
import subprocess
import sys
import threading
import time
import traceback
import urllib.error
import urllib.parse
import urllib.request
import webbrowser

import tkinter as tk
from tkinter import filedialog, messagebox, ttk


HERE = os.path.dirname(os.path.abspath(__file__))
PROJECT_DIR = os.path.dirname(HERE)
SETTINGS_FILE = os.path.join(HERE, "backend_panel_settings.json")
CRASH_LOG = os.path.join(HERE, "backend_panel_error.log")

DEFAULTS = {
    "xampp_dir": r"C:\xampp",
    "site_folder": "valcity",
    "db_name": "valcity_market",
    "db_user": "root",
    "db_password": "",
    "backup_dir": "",   # empty = hidden vault in %LOCALAPPDATA%\\ValcityMarket\\vault
}

NO_WINDOW = getattr(subprocess, "CREATE_NO_WINDOW", 0x08000000)
NEW_GROUP = getattr(subprocess, "CREATE_NEW_PROCESS_GROUP", 0x00000200)


# ----------------------------------------------------------------------
# Small helpers
# ----------------------------------------------------------------------

def load_settings():
    settings = dict(DEFAULTS)
    try:
        with open(SETTINGS_FILE, "r", encoding="utf-8") as handle:
            stored = json.load(handle)
        if isinstance(stored, dict):
            settings.update({k: v for k, v in stored.items() if k in DEFAULTS})
    except (OSError, ValueError):
        pass
    return settings


def save_settings(settings):
    with open(SETTINGS_FILE, "w", encoding="utf-8") as handle:
        json.dump(settings, handle, indent=2)


def run(cmd, timeout=30, env=None, stdin=None, cwd=None):
    """Run a command without a console window. Returns (exit_code, output)."""
    try:
        result = subprocess.run(
            cmd,
            stdin=stdin if stdin is not None else subprocess.DEVNULL,
            stdout=subprocess.PIPE,
            stderr=subprocess.STDOUT,
            timeout=timeout,
            env=env,
            cwd=cwd,
            creationflags=NO_WINDOW,
        )
    except subprocess.TimeoutExpired:
        return -1, "Timed out after %d seconds." % timeout
    except OSError as error:
        return -1, str(error)
    output = result.stdout.decode("utf-8", errors="replace").strip()
    return result.returncode, output


def port_open(port, host="127.0.0.1"):
    try:
        with socket.create_connection((host, port), timeout=0.4):
            return True
    except OSError:
        return False


def pids_of(image):
    code, out = run(["tasklist", "/FI", "IMAGENAME eq %s" % image, "/FO", "CSV", "/NH"], timeout=10)
    pids = []
    if code != 0:
        return pids
    for line in out.splitlines():
        parts = [p.strip('"') for p in line.split('","')]
        if len(parts) >= 2 and parts[0].lower() == image.lower() and parts[1].isdigit():
            pids.append(int(parts[1]))
    return pids


def port_owner(port):
    """Name and PID of whatever program listens on a port, if any."""
    code, out = run(["netstat", "-ano", "-p", "TCP"], timeout=10)
    if code != 0:
        return None, None
    for line in out.splitlines():
        cols = line.split()
        if len(cols) >= 5 and cols[3].upper() == "LISTENING" and cols[1].endswith(":%d" % port):
            pid = int(cols[4]) if cols[4].isdigit() else None
            if pid is None:
                continue
            code, name_out = run(["tasklist", "/FI", "PID eq %d" % pid, "/FO", "CSV", "/NH"], timeout=10)
            name = name_out.split('","')[0].strip('"') if code == 0 and name_out.startswith('"') else "another program"
            return name, pid
    return None, None


def tail(path, lines=8):
    try:
        with open(path, "rb") as handle:
            handle.seek(0, os.SEEK_END)
            size = handle.tell()
            handle.seek(max(0, size - 6000))
            text = handle.read().decode("utf-8", errors="replace")
    except OSError:
        return ""
    return "\n".join(text.strip().splitlines()[-lines:])


def http_status(url, timeout=2.5):
    try:
        with urllib.request.urlopen(url, timeout=timeout) as response:
            return response.status
    except urllib.error.HTTPError as error:
        return error.code
    except (urllib.error.URLError, OSError, ValueError):
        return None


def same_path(a, b):
    return os.path.normcase(os.path.realpath(a)) == os.path.normcase(os.path.realpath(b))


# ----------------------------------------------------------------------
# Backend: everything that is not drawing the window
# ----------------------------------------------------------------------

class Backend:
    def __init__(self, settings, log):
        self.settings = settings
        self.log = log
        if not re.match(r"^[A-Za-z0-9_]+$", settings["db_name"]):
            raise ValueError("db_name may only use letters, numbers and _")
        if not re.match(r"^[A-Za-z0-9_\-]+$", settings["site_folder"]):
            raise ValueError("site_folder may only use letters, numbers, - and _")
        self.refresh_paths()

    # -- paths and ports ------------------------------------------------

    def refresh_paths(self):
        x = self.settings["xampp_dir"]
        self.xampp = x
        self.httpd = os.path.join(x, "apache", "bin", "httpd.exe")
        self.httpd_conf = os.path.join(x, "apache", "conf", "httpd.conf")
        self.ssl_conf = os.path.join(x, "apache", "conf", "extra", "httpd-ssl.conf")
        self.apache_log = os.path.join(x, "apache", "logs", "error.log")
        self.apache_pid = os.path.join(x, "apache", "logs", "httpd.pid")
        self.mysqld = os.path.join(x, "mysql", "bin", "mysqld.exe")
        self.mysql = os.path.join(x, "mysql", "bin", "mysql.exe")
        self.mysqladmin = os.path.join(x, "mysql", "bin", "mysqladmin.exe")
        self.my_ini = os.path.join(x, "mysql", "bin", "my.ini")
        self.mysql_data = os.path.join(x, "mysql", "data")
        self.php = os.path.join(x, "php", "php.exe")
        self.htdocs = self.read_document_root() or os.path.join(x, "htdocs")
        self.site_link = os.path.join(self.htdocs, self.settings["site_folder"])
        self.web_port = self.read_listen_port(self.httpd_conf, 80)
        self.ssl_port = self.read_listen_port(self.ssl_conf, 443)
        self.db_port = self.read_mysql_port()
        self.mysql_log = os.path.join(self.mysql_data, self.read_mysql_log_name())

    def xampp_ok(self):
        return os.path.isfile(self.httpd) and os.path.isfile(self.mysqld)

    @staticmethod
    def read_listen_port(conf, fallback):
        try:
            with open(conf, "r", encoding="utf-8", errors="replace") as handle:
                for line in handle:
                    match = re.match(r"^\s*Listen\s+(\S+)", line)
                    if match:
                        port = match.group(1).rsplit(":", 1)[-1]
                        if port.isdigit():
                            return int(port)
        except OSError:
            pass
        return fallback

    def read_document_root(self):
        try:
            with open(self.httpd_conf, "r", encoding="utf-8", errors="replace") as handle:
                for line in handle:
                    match = re.match(r'^\s*DocumentRoot\s+"?([^"]+)"?', line)
                    if match:
                        return os.path.normpath(match.group(1).strip())
        except OSError:
            pass
        return None

    def read_my_ini(self, key, section="mysqld"):
        current = None
        try:
            with open(self.my_ini, "r", encoding="utf-8", errors="replace") as handle:
                for line in handle:
                    line = line.strip()
                    if line.startswith("["):
                        current = line.strip("[]").strip().lower()
                    elif current == section:
                        match = re.match(r"^%s\s*=\s*\"?([^\"#]+)\"?" % re.escape(key), line)
                        if match:
                            return match.group(1).strip()
        except OSError:
            pass
        return None

    def read_mysql_port(self):
        value = self.read_my_ini("port")
        return int(value) if value and value.isdigit() else 3306

    def read_mysql_log_name(self):
        value = self.read_my_ini("log_error")
        return os.path.basename(value) if value else "mysql_error.log"

    # -- urls -----------------------------------------------------------

    def base_url(self):
        host = "http://localhost" if self.web_port == 80 else "http://localhost:%d" % self.web_port
        return "%s/%s/" % (host, self.settings["site_folder"])

    def page_url(self, relative):
        return self.base_url() + urllib.parse.quote(relative)

    def phpmyadmin_url(self):
        host = "http://localhost" if self.web_port == 80 else "http://localhost:%d" % self.web_port
        return host + "/phpmyadmin/"

    def api_exists(self):
        return os.path.isfile(os.path.join(PROJECT_DIR, "api", "index.php"))

    # -- status ---------------------------------------------------------

    def service_state(self, image, port):
        pids = pids_of(image)
        listening = port_open(port)
        if pids and listening:
            return {"state": "running", "pids": pids}
        if listening:
            owner, pid = port_owner(port)
            return {"state": "blocked", "pids": [], "owner": owner or "another program", "owner_pid": pid}
        if pids:
            return {"state": "starting", "pids": pids}
        return {"state": "stopped", "pids": []}

    def link_state(self):
        if not os.path.lexists(self.site_link):
            return "missing"
        if os.path.exists(self.site_link) and same_path(self.site_link, PROJECT_DIR):
            return "linked"
        return "other"

    def mysql_cmd(self, *args):
        cmd = [self.mysql, "-u", self.settings["db_user"], "-h", "127.0.0.1",
               "-P", str(self.db_port), "--default-character-set=utf8mb4"]
        return cmd + list(args)

    def mysql_env(self):
        env = dict(os.environ)
        if self.settings.get("db_password"):
            env["MYSQL_PWD"] = self.settings["db_password"]
        return env

    def database_state(self):
        name = self.settings["db_name"]
        sql = ("SELECT (SELECT COUNT(*) FROM information_schema.SCHEMATA WHERE SCHEMA_NAME='%s'),"
               " (SELECT COUNT(*) FROM information_schema.TABLES WHERE TABLE_SCHEMA='%s')") % (name, name)
        code, out = run(self.mysql_cmd("-N", "-B", "-e", sql), timeout=10, env=self.mysql_env())
        if code != 0:
            return {"state": "error", "message": out.splitlines()[-1] if out else "mysql.exe failed"}
        parts = out.split()
        if len(parts) == 2 and parts[0] == "1":
            tables = int(parts[1])
            # A database with no tables still needs schema.sql / seed.sql, so it is not "ready".
            return {"state": "ready" if tables > 0 else "uninitialized", "tables": tables}
        return {"state": "missing"}

    CONFIG_MARK = "Managed by the Backend Panel"

    def app_config_path(self):
        return os.path.join(PROJECT_DIR, "backend", "config", "config.local.php")

    def sync_app_config(self):
        """Keep the website's database settings (backend/config/config.local.php) in step with
        this PC's MySQL, so the Panel saying "ready" and /api/health agree.

        A file the Panel wrote itself is rewritten when the port, name, user or password change.
        A hand-made file is never edited; a mismatch is reported in the log instead."""
        want = {"host": "127.0.0.1", "port": int(self.db_port), "name": self.settings["db_name"],
                "user": self.settings["db_user"], "password": self.settings.get("db_password", "")}
        path = self.app_config_path()
        text = None
        if os.path.isfile(path):
            try:
                with open(path, "r", encoding="utf-8") as handle:
                    text = handle.read()
            except OSError:
                return
        default = {"port": 3306, "name": "valcity_market", "user": "root"}
        custom = (want["port"] != default["port"] or want["name"] != default["name"]
                  or want["user"] != default["user"] or bool(want["password"]))

        if text is None:
            if not custom:
                return  # the built-in defaults already match
        elif self.CONFIG_MARK not in text:
            import re
            found = {}
            for key in ("port", "name", "user"):
                match = re.search(r"""['"]%s['"]\s*=>\s*['"]?([^'",\s]+)""" % key, text)
                if match:
                    found[key] = match.group(1)
            wrong = [k for k in ("port", "name", "user") if k in found and str(found[k]) != str(want[k])]
            signature = tuple((k, found[k], str(want[k])) for k in wrong)
            if wrong and signature != getattr(self, "_config_warned", None):
                self._config_warned = signature
                self.log("backend\\config\\config.local.php (made by hand) does not match this PC's MySQL (%s). "
                         "The website may answer 503 until it is corrected."
                         % ", ".join("%s is %s, MySQL uses %s" % (k, found[k], want[k]) for k in wrong), "bad")
            return

        def quote(value):
            bs = chr(92)
            return "'" + str(value).replace(bs, bs + bs).replace("'", bs + "'") + "'"

        lines = [
            "<?php",
            "/* %s. Rewritten when the Panel's MySQL settings change; not uploaded online." % self.CONFIG_MARK,
            "   Edit tools\\backend_panel_settings.json instead of this file. */",
            "return [",
            "    'db' => [",
            "        'host'     => %s," % quote(want["host"]),
            "        'port'     => %d," % want["port"],
            "        'name'     => %s," % quote(want["name"]),
            "        'user'     => %s," % quote(want["user"]),
            "        'password' => %s," % quote(want["password"]),
            "    ],",
            "    'debug' => true,",
            "];",
            "",
        ]
        body = "\n".join(lines)
        if text == body:
            return
        try:
            with open(path, "w", encoding="utf-8", newline="\n") as handle:
                handle.write(body)
            self.log("Updated backend\\config\\config.local.php to match MySQL on port %d." % want["port"], "ok")
        except OSError as error:
            self.log("Could not update backend\\config\\config.local.php: %s" % error, "bad")

    def php_version(self):
        if not os.path.isfile(self.php):
            return None
        code, out = run([self.php, "-r", "echo PHP_VERSION;"], timeout=15)
        return out.strip() if code == 0 else None

    def snapshot(self):
        snap = {
            "web": self.service_state("httpd.exe", self.web_port),
            "db": self.service_state("mysqld.exe", self.db_port),
            "link": self.link_state(),
            "api_exists": self.api_exists(),
            "database": None,
            "site": None,
            "api": None,
        }
        self.sync_app_config()
        if snap["db"]["state"] == "running":
            snap["database"] = self.database_state()
        if snap["web"]["state"] == "running" and snap["link"] == "linked":
            snap["site"] = http_status(self.page_url("Admin Portal/index.html"))
            if snap["api_exists"]:
                snap["api"] = http_status(self.base_url() + "api/health")
        return snap

    # -- actions --------------------------------------------------------

    def wait_for(self, check, seconds):
        deadline = time.time() + seconds
        while time.time() < deadline:
            if check():
                return True
            time.sleep(0.4)
        return check()

    def start_apache(self):
        state = self.service_state("httpd.exe", self.web_port)
        if state["state"] == "running":
            self.log("Apache is already running on port %d." % self.web_port)
            return True
        if state["state"] == "blocked":
            self.log("Apache cannot start: port %d is used by %s (PID %s). Close that program first."
                     % (self.web_port, state["owner"], state["owner_pid"]), "bad")
            return False
        if port_open(self.ssl_port) and not pids_of("httpd.exe"):
            owner, pid = port_owner(self.ssl_port)
            self.log("Apache cannot start: port %d (HTTPS) is used by %s (PID %s)."
                     % (self.ssl_port, owner or "another program", pid), "bad")
            return False
        if state["state"] == "starting":
            self.log("Found a stuck httpd.exe, stopping it first.", "warn")
            run(["taskkill", "/F", "/T", "/IM", "httpd.exe"], timeout=15)
            time.sleep(1)

        self.log("Starting Apache...")
        subprocess.Popen(
            [self.httpd], cwd=self.xampp,
            stdin=subprocess.DEVNULL, stdout=subprocess.DEVNULL, stderr=subprocess.DEVNULL,
            creationflags=NO_WINDOW | NEW_GROUP, close_fds=True,
        )
        if self.wait_for(lambda: port_open(self.web_port), 12):
            self.log("Apache is running on port %d." % self.web_port, "ok")
            return True
        self.log("Apache did not start. Last lines of apache\\logs\\error.log:", "bad")
        self.log(tail(self.apache_log) or "(log is empty)", "dim")
        return False

    def stop_apache(self):
        if not pids_of("httpd.exe"):
            self.log("Apache is not running.")
            return True
        self.log("Stopping Apache...")
        run(["taskkill", "/F", "/T", "/IM", "httpd.exe"], timeout=20)
        try:
            os.remove(self.apache_pid)
        except OSError:
            pass
        if self.wait_for(lambda: not pids_of("httpd.exe") and not port_open(self.web_port), 10):
            self.log("Apache stopped.", "ok")
            return True
        self.log("Apache is still running. Try again, or end httpd.exe in Task Manager.", "bad")
        return False

    def start_mysql(self):
        state = self.service_state("mysqld.exe", self.db_port)
        if state["state"] == "running":
            self.log("MySQL is already running on port %d." % self.db_port)
            return True
        if state["state"] == "blocked":
            self.log("MySQL cannot start: port %d is used by %s (PID %s). Close that program first."
                     % (self.db_port, state["owner"], state["owner_pid"]), "bad")
            return False
        if state["state"] == "starting":
            self.log("mysqld.exe is already starting, waiting for it...", "warn")
        else:
            self.log("Starting MySQL...")
            subprocess.Popen(
                [self.mysqld, "--defaults-file=" + self.my_ini, "--standalone"], cwd=self.xampp,
                stdin=subprocess.DEVNULL, stdout=subprocess.DEVNULL, stderr=subprocess.DEVNULL,
                creationflags=NO_WINDOW | NEW_GROUP, close_fds=True,
            )
        if self.wait_for(lambda: port_open(self.db_port), 25):
            self.log("MySQL is running on port %d." % self.db_port, "ok")
            return True
        self.log("MySQL did not start. Last lines of %s:" % os.path.basename(self.mysql_log), "bad")
        self.log(tail(self.mysql_log) or "(log is empty)", "dim")
        return False

    def stop_mysql(self):
        if not pids_of("mysqld.exe"):
            self.log("MySQL is not running.")
            return True
        self.log("Stopping MySQL (clean shutdown)...")
        cmd = [self.mysqladmin, "-u", self.settings["db_user"], "-h", "127.0.0.1",
               "-P", str(self.db_port), "shutdown"]
        code, out = run(cmd, timeout=30, env=self.mysql_env())
        stopped = code == 0 and self.wait_for(lambda: not pids_of("mysqld.exe"), 20)
        if not stopped:
            if out:
                self.log(out.splitlines()[-1], "dim")
            self.log("Clean shutdown failed, forcing mysqld.exe to close.", "warn")
            run(["taskkill", "/F", "/T", "/IM", "mysqld.exe"], timeout=20)
            stopped = self.wait_for(lambda: not pids_of("mysqld.exe"), 10)
            pid_file = os.path.join(self.mysql_data, os.environ.get("COMPUTERNAME", "") + ".pid")
            try:
                os.remove(pid_file)
            except OSError:
                pass
        if stopped:
            self.log("MySQL stopped.", "ok")
            return True
        self.log("MySQL is still running. End mysqld.exe in Task Manager.", "bad")
        return False

    def start_all(self):
        if self.start_mysql():
            self.start_apache()

    def stop_all(self):
        self.stop_apache()
        self.stop_mysql()

    def link_project(self):
        state = self.link_state()
        if state == "linked":
            self.log("%s already points at this project." % self.site_link)
            return True
        if state == "other":
            self.log("%s already exists and is not this project. Rename or remove it, "
                     "or set another site_folder in backend_panel_settings.json." % self.site_link, "bad")
            return False
        self.log("Linking %s to this project folder..." % self.site_link)
        code, out = run(["cmd", "/c", "mklink", "/J", self.site_link, PROJECT_DIR], timeout=15)
        if code == 0 and self.link_state() == "linked":
            self.log("Linked. The site is at %s" % self.base_url(), "ok")
            return True
        self.log("Could not create the link: %s" % (out or "mklink failed"), "bad")
        return False

    # -- backup vault ---------------------------------------------------
    # Backups live outside the project, in a hidden folder that belongs to
    # this PC: %LOCALAPPDATA%\ValcityMarket\vault (or "backup_dir" in the
    # settings file). Only this panel lists and opens it.

    def vault_dir(self):
        custom = (self.settings.get("backup_dir") or "").strip()
        if custom:
            return os.path.normpath(custom)
        base = os.environ.get("LOCALAPPDATA") or os.path.expanduser("~")
        return os.path.join(base, "ValcityMarket", "vault")

    def ensure_vault(self):
        path = self.vault_dir()
        os.makedirs(path, exist_ok=True)
        if not (self.settings.get("backup_dir") or "").strip():
            for folder in (os.path.dirname(path), path):
                run(["attrib", "+h", "+s", folder], timeout=10)
        return path

    def script_env(self):
        """Tell backup.php / restore.php what this PC's XAMPP and database look like."""
        env = self.mysql_env()
        env["VALCITY_BACKUP_DIR"] = self.ensure_vault()
        env["VALCITY_MYSQLDUMP"] = os.path.join(self.xampp, "mysql", "bin", "mysqldump.exe")
        env["VALCITY_MYSQL"] = self.mysql
        env["VALCITY_DB_HOST"] = "127.0.0.1"
        env["VALCITY_DB_PORT"] = str(self.db_port)
        env["VALCITY_DB_NAME"] = self.settings["db_name"]
        env["VALCITY_DB_USER"] = self.settings["db_user"]
        # Only an explicit panel password is passed on. Otherwise backup.php / restore.php read the
        # password from backend/config/config.local.php; an empty value here would override it.
        if self.settings.get("db_password"):
            env["VALCITY_DB_PASS"] = self.settings["db_password"]
        else:
            env.pop("VALCITY_DB_PASS", None)
        return env

    def run_tool(self, script_name, args, timeout):
        script = os.path.join(HERE, script_name)
        if not os.path.isfile(self.php) or not os.path.isfile(script):
            return -1, "php.exe or tools\\%s was not found." % script_name
        return run([self.php, script] + list(args), timeout=timeout, env=self.script_env(), cwd=PROJECT_DIR)

    def list_backups(self):
        folder = self.vault_dir()
        items = []
        try:
            names = os.listdir(folder)
        except OSError:
            return items
        for name in names:
            if not (name.startswith("valcity_") and name.lower().endswith(".sql")):
                continue
            path = os.path.join(folder, name)
            try:
                info = os.stat(path)
            except OSError:
                continue
            if name.startswith("valcity_auto_"):
                kind = "Automatic"
            elif name.startswith("valcity_pre-migrate_"):
                kind = "Pre-migration"
            elif name.startswith("valcity_before-restore_"):
                kind = "Safety copy"
            elif name.startswith("valcity_imported_"):
                kind = "Imported"
            else:
                kind = "Manual"
            items.append({"name": name, "path": path, "kind": kind,
                          "size": info.st_size, "mtime": info.st_mtime})
        items.sort(key=lambda item: item["mtime"], reverse=True)
        return items

    def mysql_running(self):
        return self.service_state("mysqld.exe", self.db_port)["state"] == "running"

    def backup_database(self, label="", title="Backing up"):
        if not self.mysql_running():
            self.log("Start MySQL first, then back up the database.", "warn")
            return False
        self.log("%s database %s..." % (title, self.settings["db_name"]))
        code, out = self.run_tool("backup.php", [label] if label else [], 180)
        if code == 0:
            self.log(out.splitlines()[-1] if out else "Backup saved.", "ok")
            return True
        self.log("Backup failed: %s" % (out or "no details"), "bad")
        return False

    def daily_backup_done(self):
        prefix = "valcity_auto_" + time.strftime("%Y-%m-%d")
        try:
            return any(n.startswith(prefix) and n.lower().endswith(".sql") for n in os.listdir(self.vault_dir()))
        except OSError:
            return False

    def daily_backup(self):
        if self.daily_backup_done():
            return True
        return self.backup_database("auto", "Daily backup of")

    def restore_backup(self, path):
        if not self.mysql_running():
            self.log("Start MySQL first, then restore.", "warn")
            return False
        self.log("Restoring %s (a safety copy of the current data is saved first)..." % os.path.basename(path), "warn")
        code, out = self.run_tool("restore.php", [path, "--yes"], 900)
        if code == 0:
            self.log("Restored from %s. The previous data is kept as a safety copy." % os.path.basename(path), "ok")
            return True
        self.log("Restore failed: %s" % (out or "no details"), "bad")
        return False

    def import_backup(self, source):
        """Copy a .sql file chosen by the user into the vault. Returns (ok, message)."""
        try:
            with open(source, "rb") as handle:
                head = handle.read(400000)
        except OSError as error:
            return False, "Could not read the file: %s" % error
        if len(head) < 500 or b"CREATE TABLE" not in head:
            return False, "That file does not look like a database backup (no tables found)."
        target = os.path.join(self.ensure_vault(), "valcity_imported_%s.sql" % time.strftime("%Y-%m-%d_%H%M%S"))
        try:
            shutil.copy2(source, target)
        except OSError as error:
            return False, "Could not copy the file into the vault: %s" % error
        return True, os.path.basename(target)

    def legacy_backups(self):
        folder = os.path.join(PROJECT_DIR, "backups")
        try:
            return [os.path.join(folder, n) for n in os.listdir(folder)
                    if n.startswith("valcity_") and n.lower().endswith(".sql")]
        except OSError:
            return []

    def move_legacy_backups(self):
        vault = self.ensure_vault()
        moved = 0
        for path in self.legacy_backups():
            try:
                shutil.move(path, os.path.join(vault, os.path.basename(path)))
                moved += 1
            except OSError as error:
                self.log("Could not move %s: %s" % (os.path.basename(path), error), "bad")
        self.log("Moved %d old backup(s) from the project folder into the private vault." % moved, "ok")
        return True

    def create_database(self):
        state = self.database_state()
        name = self.settings["db_name"]
        if state["state"] == "error":
            self.log("Cannot reach MySQL: %s" % state["message"], "bad")
            return False
        if state["state"] == "ready":
            self.log("Database %s already exists (%d tables). Nothing changed." % (name, state["tables"]))
            return True

        self.log("Creating database %s..." % name)
        sql = ("CREATE DATABASE IF NOT EXISTS `%s` CHARACTER SET utf8mb4 COLLATE utf8mb4_unicode_ci" % name)
        code, out = run(self.mysql_cmd("-e", sql), timeout=20, env=self.mysql_env())
        if code != 0:
            self.log("CREATE DATABASE failed: %s" % out, "bad")
            return False

        loaded = False
        for filename in ("schema.sql", "seed.sql"):
            path = os.path.join(PROJECT_DIR, "database", filename)
            if not os.path.isfile(path):
                continue
            self.log("Running database\\%s..." % filename)
            with open(path, "rb") as handle:
                code, out = run(self.mysql_cmd(name), timeout=120, env=self.mysql_env(), stdin=handle)
            if code != 0:
                self.log("%s failed: %s" % (filename, out), "bad")
                return False
            loaded = True

        if loaded:
            self.run_migrations()
            self.log("Database %s is ready." % name, "ok")
        else:
            self.log("Created an empty %s. The tables come with database\\schema.sql in phase B0." % name, "ok")
        return True

    def run_migrations(self):
        script = os.path.join(PROJECT_DIR, "tools", "migrate.php")
        if not os.path.isfile(self.php) or not os.path.isfile(script):
            return False
        code, out = run([self.php, script, "--no-backup"], timeout=60, env=self.script_env(), cwd=PROJECT_DIR)
        for line in (out or "").splitlines():
            line = line.strip()
            if line:
                self.log(line, "ok" if code == 0 else "bad")
        return code == 0

    def auto_setup_if_needed(self):
        logs_dir = os.path.join(PROJECT_DIR, "backend", "logs")
        os.makedirs(logs_dir, exist_ok=True)
        if not self.xampp_ok():
            return
        web_up = self.service_state(self.web_port, "httpd.exe")["state"] == "running"
        db_up = self.service_state(self.db_port, "mysqld.exe")["state"] == "running"
        if not web_up or not db_up:
            self.start_all()
        if self.link_state() == "missing":
            self.link_project()
        for _ in range(20):
            if self.service_state(self.db_port, "mysqld.exe")["state"] == "running":
                break
            time.sleep(0.5)
        db_state = self.database_state()
        if db_state["state"] in ("missing", "uninitialized"):
            self.create_database()


# ----------------------------------------------------------------------
# Window
# ----------------------------------------------------------------------

PAPER = "#eef1ed"
CARD = "#ffffff"
LINE = "#d9dfd8"
INK = "#1b2a23"
MUTED = "#5d6b64"
HEADER = "#1e4636"
HEADER_INK = "#eef5f0"
HEADER_MUTED = "#a9c2b5"
GREEN = "#2a9a5e"
GREY = "#a4aea9"
AMBER = "#d48a0c"
RED = "#c23f2b"
LOG_BG = "#16211c"
LOG_INK = "#d3e0d9"

BUTTONS = {
    "plain": ("#e6ebe6", "#d8dfd9", INK),
    "primary": ("#2a7a52", "#226544", "#ffffff"),
    "danger": ("#f3e2de", "#ebd0ca", "#8c2a1b"),
    "header": ("#2c5b48", "#376b56", HEADER_INK),
    "backup": ("#1f5f8b", "#2878ad", "#ffffff"),
    "restore": ("#a8661a", "#c27a24", "#ffffff"),
    "portal": ("#1f8a52", "#27a361", "#ffffff"),
    "startall": ("#22c55e", "#4ade80", "#06260f"),
}


class Row:
    """One status line: coloured dot, title, detail text and buttons."""

    def __init__(self, parent, title, detail):
        self.frame = tk.Frame(parent, bg=CARD)
        self.frame.columnconfigure(1, weight=1)
        self.dot = tk.Canvas(self.frame, width=14, height=14, bg=CARD, highlightthickness=0)
        self.oval = self.dot.create_oval(2, 2, 12, 12, fill=GREY, outline="")
        self.dot.grid(row=0, column=0, rowspan=2, sticky="n", padx=(16, 12), pady=(15, 0))
        self.title = tk.Label(self.frame, text=title, bg=CARD, fg=INK, font=("Segoe UI Semibold", 10), anchor="w")
        self.title.grid(row=0, column=1, sticky="w", pady=(10, 0))
        self.detail = tk.Label(self.frame, text=detail, bg=CARD, fg=MUTED, font=("Segoe UI", 9),
                               anchor="w", justify="left", wraplength=300)
        self.detail.grid(row=1, column=1, sticky="w", pady=(0, 10))
        self.buttons = tk.Frame(self.frame, bg=CARD)
        self.buttons.grid(row=0, column=2, rowspan=2, sticky="e", padx=(8, 14))

    def set(self, colour, detail):
        self.dot.itemconfig(self.oval, fill=colour)
        if self.detail.cget("text") != detail:
            self.detail.config(text=detail)


class StackedRow(Row):
    """Status block for a half-width card: dot and title on top, detail, then buttons."""

    def __init__(self, parent, title, detail):
        self.frame = tk.Frame(parent, bg=CARD)
        self.dot = tk.Canvas(self.frame, width=14, height=14, bg=CARD, highlightthickness=0)
        self.oval = self.dot.create_oval(2, 2, 12, 12, fill=GREY, outline="")
        self.dot.grid(row=0, column=0, sticky="w", padx=(16, 8), pady=(16, 0))
        self.title = tk.Label(self.frame, text=title, bg=CARD, fg=INK, font=("Segoe UI Semibold", 11), anchor="w")
        self.title.grid(row=0, column=1, sticky="w", pady=(14, 0))
        self.detail = tk.Label(self.frame, text=detail, bg=CARD, fg=MUTED, font=("Segoe UI", 9),
                               anchor="w", justify="left", wraplength=300)
        self.detail.grid(row=1, column=0, columnspan=2, sticky="w", padx=16, pady=(4, 10))
        self.buttons = tk.Frame(self.frame, bg=CARD)
        self.buttons.grid(row=2, column=0, columnspan=2, sticky="w", padx=13, pady=(0, 14))
        self.frame.columnconfigure(1, weight=1)


DISABLED_BG = "#f0f2ef"
DISABLED_INK = "#a9b2ad"


def make_button(parent, text, command, kind="plain", font=("Segoe UI", 9), padx=12, pady=4, **extra):
    bg, hover, fg = BUTTONS[kind]
    button = tk.Button(parent, text=text, command=command, bg=bg, fg=fg, activebackground=hover,
                       activeforeground=fg, disabledforeground=DISABLED_INK, relief="flat", bd=0,
                       highlightthickness=0, padx=padx, pady=pady, cursor="hand2", font=font, **extra)
    button.kind_bg = bg
    button.bind("<Enter>", lambda e: button.config(bg=hover) if str(button["state"]) == "normal" else None)
    button.bind("<Leave>", lambda e: button.config(bg=bg if str(button["state"]) == "normal" else DISABLED_BG))
    return button


def set_enabled(button, enabled):
    state = "normal" if enabled else "disabled"
    if str(button["state"]) != state:
        button.config(state=state, cursor="hand2" if enabled else "arrow",
                      bg=button.kind_bg if enabled else DISABLED_BG)


class App:
    POLL_SECONDS = 3

    def __init__(self, root, settings):
        self.root = root
        self.ui_queue = queue.Queue()
        self.jobs = queue.Queue()
        self.poll_now = threading.Event()
        self.busy_jobs = 0
        self.busy = False
        self.closing = False
        self.snap = None
        self.next_daily_try = 0.0

        self.backend = Backend(settings, self.log)
        if not self.backend.xampp_ok():
            self.ask_for_xampp(settings)

        self.build()
        self.log("Panel ready. Project folder: %s" % PROJECT_DIR, "dim")
        threading.Thread(target=self.worker_loop, daemon=True).start()
        threading.Thread(target=self.poll_loop, daemon=True).start()
        self.jobs.put((self.load_php_version, False))
        self.root.after(120, self.drain)
        self.root.after(400, self.auto_setup_on_startup)
        self.root.after(800, self.offer_legacy_move)

    def auto_setup_on_startup(self):
        if not self.busy:
            self.queue_job(self.backend.auto_setup_if_needed)

    # -- setup ----------------------------------------------------------

    def ask_for_xampp(self, settings):
        messagebox.showinfo(
            "XAMPP not found",
            "XAMPP was not found at %s.\n\nPick the folder where XAMPP is installed "
            "(the one that contains apache and mysql)." % settings["xampp_dir"])
        folder = filedialog.askdirectory(title="Choose the XAMPP folder")
        if folder:
            settings["xampp_dir"] = os.path.normpath(folder)
            self.backend.refresh_paths()
            if self.backend.xampp_ok():
                save_settings(settings)
                return
        messagebox.showerror("XAMPP not found",
                             "The panel needs XAMPP (Apache + MySQL + PHP). Install it from "
                             "apachefriends.org, then open the panel again.")
        raise SystemExit(1)

    def build(self):
        root = self.root
        root.title("Backend Panel - Valencia City Public Market")
        root.configure(bg=PAPER)
        header = tk.Frame(root, bg=HEADER)
        header.pack(fill="x")
        heading = tk.Frame(header, bg=HEADER)
        heading.pack(side="left", padx=22, pady=16)
        tk.Label(heading, text="Backend Panel", bg=HEADER, fg=HEADER_INK,
                 font=("Segoe UI Semibold", 16)).pack(anchor="w")
        self.subtitle = tk.Label(heading, text="Valencia City Public Market, running on this PC",
                                 bg=HEADER, fg=HEADER_MUTED, font=("Segoe UI", 9))
        self.subtitle.pack(anchor="w")
        actions = tk.Frame(header, bg=HEADER)
        actions.pack(side="right", padx=22)
        self.btn_start_all = make_button(actions, "▶  START ALL", lambda: self.queue_job(self.backend.start_all), "startall",
                                         font=("Segoe UI Semibold", 15), padx=30, pady=12)
        self.btn_start_all.pack(side="left", padx=(0, 12))
        self.btn_stop_all = make_button(actions, "Stop all", lambda: self.queue_job(self.backend.stop_all), "header")
        self.btn_stop_all.pack(side="left")

        body = tk.Frame(root, bg=PAPER)
        body.pack(fill="both", expand=True, padx=22, pady=(14, 18))

        # Open (first, with big buttons)
        b = self.backend
        tk.Label(body, text="Open the system", bg=PAPER, fg=INK, font=("Segoe UI Semibold", 11)).pack(anchor="w", pady=(0, 6))
        tiles = tk.Frame(body, bg=PAPER)
        tiles.pack(fill="x", pady=(0, 8))
        portal_font = ("Segoe UI Semibold", 15)
        self.btn_admin = make_button(tiles, "Admin portal\nManage stalls and rentals",
                                     lambda: self.open_url(b.page_url("Admin Portal/index.html")),
                                     "portal", font=portal_font, pady=34)
        self.btn_staff = make_button(tiles, "Staff portal\nCollect payments, daily work",
                                     lambda: self.open_url(b.page_url("Staff Portal/index.html")),
                                     "portal", font=portal_font, pady=34)
        self.btn_renter = make_button(tiles, "Renter portal\nStall holders' own page",
                                      lambda: self.open_url(b.page_url("Renter Portal/index.html")),
                                      "portal", font=portal_font, pady=34)
        for i, tile in enumerate((self.btn_admin, self.btn_staff, self.btn_renter)):
            tiles.columnconfigure(i, weight=1, uniform="tile")
            tile.grid(row=0, column=i, sticky="ew", padx=(0 if i == 0 else 4, 0 if i == 2 else 4))
        tools = tk.Frame(body, bg=PAPER)
        tools.pack(fill="x", pady=(0, 14))
        tk.Label(tools, text="Also open:", bg=PAPER, fg=MUTED, font=("Segoe UI", 9)).pack(side="left", padx=(0, 6))
        self.btn_api = make_button(tools, "API health", lambda: self.open_url(b.base_url() + "api/health"))
        self.btn_pma = make_button(tools, "phpMyAdmin", lambda: self.open_url(b.phpmyadmin_url()))
        self.btn_folder = make_button(tools, "Project folder", lambda: self.open_file(PROJECT_DIR))
        self.btn_backups = make_button(tools, "Backup vault", self.open_backups)
        for button in (self.btn_api, self.btn_pma, self.btn_folder, self.btn_backups):
            button.pack(side="left", padx=(0, 6))
        backup_row = tk.Frame(body, bg=PAPER)
        backup_row.pack(fill="x", pady=(0, 14))
        backup_row.columnconfigure(0, weight=2, uniform="bk")
        backup_row.columnconfigure(1, weight=1, uniform="bk")
        self.btn_backup = make_button(backup_row, "Back up database now\nSaved privately on this PC. Also runs every day.",
                                      self.confirm_backup, "backup", font=("Segoe UI Semibold", 12), pady=16)
        self.btn_backup.grid(row=0, column=0, sticky="ew", padx=(0, 4))
        self.btn_restore = make_button(backup_row, "Restore backup\nPut an earlier copy back",
                                       self.open_restore_dialog, "restore", font=("Segoe UI Semibold", 12), pady=16)
        self.btn_restore.grid(row=0, column=1, sticky="ew", padx=(4, 0))

        # Services (second, side by side)
        tk.Label(body, text="Services", bg=PAPER, fg=INK, font=("Segoe UI Semibold", 11)).pack(anchor="w", pady=(0, 6))
        svc = tk.Frame(body, bg=PAPER)
        svc.pack(fill="x", pady=(0, 14))
        svc.columnconfigure(0, weight=1, uniform="svc")
        svc.columnconfigure(1, weight=1, uniform="svc")
        web_card = tk.Frame(svc, bg=LINE)
        web_card.grid(row=0, column=0, sticky="nsew", padx=(0, 6))
        db_card = tk.Frame(svc, bg=LINE)
        db_card.grid(row=0, column=1, sticky="nsew", padx=(6, 0))
        self.row_web = StackedRow(web_card, "Apache web server", "Checking...")
        self.row_web.frame.pack(fill="both", expand=True, padx=1, pady=1)
        self.btn_web_start = make_button(self.row_web.buttons, "Start", lambda: self.queue_job(self.backend.start_apache), "primary")
        self.btn_web_stop = make_button(self.row_web.buttons, "Stop", lambda: self.queue_job(self.backend.stop_apache), "danger")
        self.btn_web_log = make_button(self.row_web.buttons, "Log", lambda: self.open_file(self.backend.apache_log))
        for btn in (self.btn_web_start, self.btn_web_stop, self.btn_web_log):
            btn.pack(side="left", padx=3)
        self.row_db = StackedRow(db_card, "MySQL database server", "Checking...")
        self.row_db.frame.pack(fill="both", expand=True, padx=1, pady=1)
        self.btn_db_start = make_button(self.row_db.buttons, "Start", lambda: self.queue_job(self.backend.start_mysql), "primary")
        self.btn_db_stop = make_button(self.row_db.buttons, "Stop", lambda: self.queue_job(self.backend.stop_mysql), "danger")
        self.btn_db_log = make_button(self.row_db.buttons, "Log", lambda: self.open_file(self.backend.mysql_log))
        for btn in (self.btn_db_start, self.btn_db_stop, self.btn_db_log):
            btn.pack(side="left", padx=3)

        # Project checks
        bottom = tk.Frame(body, bg=PAPER)
        bottom.pack(fill="both", expand=True)
        bottom.columnconfigure(0, weight=1, uniform="bottom")
        bottom.columnconfigure(1, weight=1, uniform="bottom")
        bottom.rowconfigure(1, weight=1)
        tk.Label(bottom, text="This project", bg=PAPER, fg=INK, font=("Segoe UI Semibold", 11)).grid(
            row=0, column=0, sticky="w", pady=(0, 6))
        tk.Label(bottom, text="Activity", bg=PAPER, fg=INK, font=("Segoe UI Semibold", 11)).grid(
            row=0, column=1, sticky="w", pady=(0, 6), padx=(12, 0))
        project_outer = tk.Frame(bottom, bg=LINE)
        project_outer.grid(row=1, column=0, sticky="nsew", padx=(0, 6))
        project = tk.Frame(project_outer, bg=CARD)
        project.pack(fill="both", expand=True, padx=1, pady=1)
        self.row_link = Row(project, "Site address", "Checking...")
        self.row_link.frame.pack(fill="x")
        self.btn_link = make_button(self.row_link.buttons, "Link project", lambda: self.queue_job(self.backend.link_project), "primary")
        self.btn_link.pack(side="left", padx=3)
        self.divider(project)
        self.row_database = Row(project, "Database %s" % self.backend.settings["db_name"], "Checking...")
        self.row_database.frame.pack(fill="x")
        self.btn_create_db = make_button(self.row_database.buttons, "Create database", self.confirm_create_database, "primary")
        self.btn_create_db.pack(side="left", padx=3)
        self.divider(project)
        self.row_api = Row(project, "PHP API", "Checking...")
        self.row_api.frame.pack(fill="x")
        self.divider(project)
        self.row_php = Row(project, "PHP", "Checking...")
        self.row_php.frame.pack(fill="x")

        # Activity
        log_frame = tk.Frame(bottom, bg=LOG_BG)
        log_frame.grid(row=1, column=1, sticky="nsew", padx=(6, 0))
        self.log_text = tk.Text(log_frame, bg=LOG_BG, fg=LOG_INK, insertbackground=LOG_INK, relief="flat",
                                bd=0, padx=12, pady=10, font=("Consolas", 9), height=6, wrap="word", width=10)
        scroll = tk.Scrollbar(log_frame, command=self.log_text.yview)
        self.log_text.config(yscrollcommand=scroll.set, state="disabled")
        scroll.pack(side="right", fill="y")
        self.log_text.pack(side="left", fill="both", expand=True)
        self.log_text.tag_config("time", foreground="#6f8479")
        self.log_text.tag_config("ok", foreground="#7fd4a3")
        self.log_text.tag_config("warn", foreground="#f0c060")
        self.log_text.tag_config("bad", foreground="#ff8f7a")
        self.log_text.tag_config("dim", foreground="#8fa298")

        root.protocol("WM_DELETE_WINDOW", self.on_close)

        # Size the window from its contents so nothing is cut off on
        # high-DPI screens, but never taller than the screen.
        root.update_idletasks()
        width = max(root.winfo_reqwidth(), int(root.winfo_fpixels("1i") * 8.6))
        height = min(root.winfo_reqheight() + int(root.winfo_fpixels("1i") * 0.8),
                     root.winfo_screenheight() - 90)
        root.minsize(min(width, root.winfo_screenwidth() - 40), min(root.winfo_reqheight(), height))
        root.geometry("%dx%d+%d+%d" % (width, height,
                                       max(0, (root.winfo_screenwidth() - width) // 2),
                                       max(0, (root.winfo_screenheight() - height) // 2 - 30)))

    def card(self, parent, title):
        if title:
            tk.Label(parent, text=title, bg=PAPER, fg=MUTED, font=("Segoe UI Semibold", 9)).pack(anchor="w", pady=(4, 4))
        outer = tk.Frame(parent, bg=LINE)
        outer.pack(fill="x", pady=(0, 14))
        inner = tk.Frame(outer, bg=CARD)
        inner.pack(fill="both", padx=1, pady=1)
        return inner

    @staticmethod
    def divider(parent):
        tk.Frame(parent, bg="#edf0ec", height=1).pack(fill="x", padx=14)

    # -- threading ------------------------------------------------------

    def log(self, message, level="info"):
        self.ui_queue.put(("log", message, level))

    def queue_job(self, job):
        if self.busy:
            self.log("Still working on the last action, please wait.", "warn")
            return
        self.busy_jobs += 1
        self.busy = True
        self.refresh_buttons()
        self.jobs.put((job, True))

    def worker_loop(self):
        while True:
            item = self.jobs.get()
            if isinstance(item, tuple):
                job, counts_as_busy = item
            else:
                job, counts_as_busy = item, True
            try:
                job()
            except Exception as error:  # keep the panel alive whatever happens
                self.log("Error: %s" % error, "bad")
                self.log(traceback.format_exc().strip().splitlines()[-1], "dim")
            if counts_as_busy:
                self.ui_queue.put(("idle",))
            self.poll_now.set()

    def poll_loop(self):
        while True:
            try:
                snap = self.backend.snapshot()
                self.ui_queue.put(("snap", snap))
            except Exception as error:
                self.log("Status check failed: %s" % error, "bad")
            self.poll_now.wait(self.POLL_SECONDS)
            self.poll_now.clear()

    def load_php_version(self):
        self.ui_queue.put(("php", self.backend.php_version()))

    def drain(self):
        try:
            while True:
                item = self.ui_queue.get_nowait()
                kind = item[0]
                if kind == "log":
                    self.write_log(item[1], item[2])
                elif kind == "snap":
                    self.snap = item[1]
                    self.render()
                    self.maybe_daily_backup()
                elif kind == "php":
                    version = item[1]
                    if version:
                        self.row_php.set(GREEN, "PHP %s from %s" % (version, os.path.dirname(self.backend.php)))
                    else:
                        self.row_php.set(RED, "php.exe was not found in the XAMPP folder.")
                elif kind == "idle":
                    self.busy_jobs = max(0, self.busy_jobs - 1)
                    self.busy = self.busy_jobs > 0
                    self.refresh_buttons()
                elif kind == "call":
                    item[1]()
                    return
        except queue.Empty:
            pass
        self.root.after(120, self.drain)

    def write_log(self, message, level):
        self.log_text.config(state="normal")
        self.log_text.insert("end", time.strftime("%H:%M:%S  "), "time")
        self.log_text.insert("end", message + "\n", level if level != "info" else ())
        lines = int(self.log_text.index("end-1c").split(".")[0])
        if lines > 600:
            self.log_text.delete("1.0", "%d.0" % (lines - 500))
        self.log_text.see("end")
        self.log_text.config(state="disabled")

    # -- drawing status -------------------------------------------------

    def render(self):
        s = self.snap
        b = self.backend
        self.render_service(self.row_web, s["web"], b.web_port, "Apache")
        self.render_service(self.row_db, s["db"], b.db_port, "MySQL")

        url = b.base_url()
        if s["link"] == "linked":
            if s["web"]["state"] != "running":
                self.row_link.set(GREEN, "%s points at this project folder. Start Apache to open it." % url)
            elif s["site"] == 200:
                self.row_link.set(GREEN, "%s is live and serving this project folder." % url)
            else:
                self.row_link.set(AMBER, "%s is linked but the Admin page answered %s."
                                  % (url, s["site"] or "nothing"))
        elif s["link"] == "missing":
            self.row_link.set(AMBER, "Not linked yet. Link project makes %s serve this folder." % url)
        else:
            self.row_link.set(RED, "%s already exists and points somewhere else." % b.site_link)

        database = s["database"]
        if s["db"]["state"] != "running":
            self.row_database.set(GREY, "Start MySQL to check the database.")
        elif database["state"] == "ready":
            self.row_database.set(GREEN, "Ready, %d tables." % database["tables"])
        elif database["state"] == "uninitialized":
            self.row_database.set(AMBER, "The database exists but has no tables. Create database loads "
                                         "database\\schema.sql and seed.sql into it.")
        elif database["state"] == "missing":
            self.row_database.set(AMBER, "Not created yet. Create database makes it (and loads "
                                         "database\\schema.sql and seed.sql once they exist).")
        else:
            self.row_database.set(RED, "Cannot read databases: %s" % database["message"])

        if not s["api_exists"]:
            self.row_api.set(GREY, "Not built yet. api\\index.php arrives in phase B0.")
        elif s["web"]["state"] != "running" or s["link"] != "linked":
            self.row_api.set(GREY, "Start Apache and link the project to check the API.")
        elif s["api"] == 200:
            self.row_api.set(GREEN, "%sapi/health answers OK." % url)
        else:
            self.row_api.set(RED, "%sapi/health answered %s." % (url, s["api"] or "nothing"))

        running = sum(1 for k in ("web", "db") if s[k]["state"] == "running")
        self.subtitle.config(text="Valencia City Public Market, %d of 2 services running" % running)
        self.refresh_buttons()

    @staticmethod
    def render_service(row, state, port, name):
        kind = state["state"]
        if kind == "running":
            pids = ", ".join(str(p) for p in state["pids"][:3])
            row.set(GREEN, "Running on port %d (PID %s)." % (port, pids))
        elif kind == "blocked":
            row.set(RED, "Port %d is taken by %s (PID %s). Close it, then start %s."
                    % (port, state["owner"], state["owner_pid"], name))
        elif kind == "starting":
            row.set(AMBER, "%s is starting, or is stuck without answering on port %d." % (name, port))
        else:
            row.set(GREY, "Stopped. Uses port %d." % port)

    def refresh_buttons(self):
        s = self.snap
        idle = not self.busy
        web = s["web"]["state"] if s else None
        db = s["db"]["state"] if s else None
        link = s["link"] if s else None
        database = (s["database"] or {}).get("state") if s else None
        web_up = web == "running"

        set_enabled(self.btn_start_all, idle and s is not None and (web != "running" or db != "running"))
        set_enabled(self.btn_stop_all, idle and s is not None and bool(s["web"]["pids"] or s["db"]["pids"]))
        set_enabled(self.btn_web_start, idle and web in ("stopped", "starting"))
        set_enabled(self.btn_web_stop, idle and s is not None and bool(s["web"]["pids"]))
        set_enabled(self.btn_db_start, idle and db in ("stopped", "starting"))
        set_enabled(self.btn_db_stop, idle and s is not None and bool(s["db"]["pids"]))
        set_enabled(self.btn_web_log, os.path.isfile(self.backend.apache_log))
        set_enabled(self.btn_db_log, os.path.isfile(self.backend.mysql_log))
        set_enabled(self.btn_link, idle and link == "missing")
        set_enabled(self.btn_create_db, idle and database in ("missing", "uninitialized"))
        for button in (self.btn_admin, self.btn_staff, self.btn_renter):
            set_enabled(button, web_up and link == "linked")
        set_enabled(self.btn_api, web_up and link == "linked" and bool(s and s["api_exists"]))
        set_enabled(self.btn_pma, web_up and db == "running")
        set_enabled(self.btn_backup, idle and db == "running")
        set_enabled(self.btn_restore, idle)

    # -- user actions ---------------------------------------------------

    def confirm_create_database(self):
        name = self.backend.settings["db_name"]
        if messagebox.askyesno("Create database",
                               "Create the database %s on this PC's MySQL?\n\n"
                               "Other databases on this server are not touched." % name):
            self.queue_job(self.backend.create_database)

    def confirm_backup(self):
        self.queue_job(self.backend.backup_database)

    def open_backups(self):
        self.open_file(self.backend.ensure_vault())

    def maybe_daily_backup(self):
        """Once a day, as soon as MySQL and the database are up, save an automatic backup."""
        s = self.snap
        if self.busy or self.closing or not s or s["db"]["state"] != "running":
            return
        database = s["database"] or {}
        if database.get("state") != "ready" or not database.get("tables"):
            return
        if time.time() < self.next_daily_try:
            return
        if self.backend.daily_backup_done():
            self.next_daily_try = time.time() + 600
            return
        self.next_daily_try = time.time() + 1800  # if it fails, try again in 30 minutes
        self.queue_job(self.backend.daily_backup)

    def offer_legacy_move(self):
        found = self.backend.legacy_backups()
        if found and messagebox.askyesno(
                "Move old backups",
                "%d backup file(s) from earlier versions are still in the project's backups folder, "
                "where anyone can see them.\n\nMove them into the private backup vault?" % len(found)):
            self.queue_job(self.backend.move_legacy_backups)

    def open_restore_dialog(self):
        if self.busy:
            self.log("Still working on the last action, please wait.", "warn")
            return
        win = tk.Toplevel(self.root)
        win.title("Restore backup")
        win.configure(bg=PAPER)
        win.transient(self.root)
        win.geometry("760x440+%d+%d" % (self.root.winfo_rootx() + 60, self.root.winfo_rooty() + 60))
        win.minsize(620, 360)
        tk.Label(win, text="Choose a backup to put back", bg=PAPER, fg=INK,
                 font=("Segoe UI Semibold", 13)).pack(anchor="w", padx=20, pady=(16, 2))
        tk.Label(win, text="Restoring replaces all current data. A safety copy of the current data is saved first.",
                 bg=PAPER, fg=MUTED, font=("Segoe UI", 9)).pack(anchor="w", padx=20, pady=(0, 10))

        holder = tk.Frame(win, bg=LINE)
        holder.pack(fill="both", expand=True, padx=20)
        columns = ("when", "kind", "size")
        tree = ttk.Treeview(holder, columns=columns, show="headings", selectmode="browse")
        tree.heading("when", text="Saved on")
        tree.heading("kind", text="Type")
        tree.heading("size", text="Size")
        tree.column("when", width=260, anchor="w")
        tree.column("kind", width=140, anchor="w")
        tree.column("size", width=100, anchor="e")
        bar = tk.Scrollbar(holder, command=tree.yview)
        tree.config(yscrollcommand=bar.set)
        bar.pack(side="right", fill="y", padx=(0, 1), pady=1)
        tree.pack(side="left", fill="both", expand=True, padx=(1, 0), pady=1)
        empty = tk.Label(win, text="", bg=PAPER, fg=MUTED, font=("Segoe UI", 9))
        empty.pack(anchor="w", padx=20, pady=(6, 0))

        items = {}

        def fill():
            tree.delete(*tree.get_children())
            items.clear()
            for item in self.backend.list_backups():
                when = time.strftime("%A, %d %B %Y  %I:%M %p", time.localtime(item["mtime"]))
                size = "%.1f KB" % (item["size"] / 1024) if item["size"] < 1048576 else "%.1f MB" % (item["size"] / 1048576)
                tree.insert("", "end", iid=item["path"], values=(when, item["kind"], size))
                items[item["path"]] = item
            empty.config(text="" if items else "No backups yet. Use Back up database now, or import a backup file.")
            if items:
                first = tree.get_children()[0]
                tree.selection_set(first)

        def selected():
            chosen = tree.selection()
            return items.get(chosen[0]) if chosen else None

        def do_restore():
            item = selected()
            if not item:
                return
            if not self.backend.mysql_running():
                messagebox.showwarning("MySQL is stopped", "Start MySQL first, then restore.", parent=win)
                return
            when = time.strftime("%d %B %Y, %I:%M %p", time.localtime(item["mtime"]))
            if messagebox.askyesno(
                    "Restore this backup?",
                    "Put back the %s backup from %s?\n\nAll current data in %s will be replaced.\n"
                    "A safety copy of the current data is saved first, so this can be undone."
                    % (item["kind"].lower(), when, self.backend.settings["db_name"]),
                    icon="warning", parent=win):
                win.destroy()
                self.queue_job(lambda: self.backend.restore_backup(item["path"]))

        def do_export():
            item = selected()
            if not item:
                return
            target = filedialog.asksaveasfilename(parent=win, title="Save a copy of this backup",
                                                  initialfile=item["name"], defaultextension=".sql",
                                                  filetypes=[("Database backup", "*.sql")])
            if target:
                try:
                    shutil.copy2(item["path"], target)
                    self.log("Copied %s to %s" % (item["name"], target), "ok")
                except OSError as error:
                    messagebox.showerror("Could not copy", str(error), parent=win)

        def do_import():
            source = filedialog.askopenfilename(parent=win, title="Choose a backup file",
                                                filetypes=[("Database backup", "*.sql"), ("All files", "*.*")])
            if not source:
                return
            ok, message = self.backend.import_backup(source)
            if ok:
                self.log("Imported backup as %s" % message, "ok")
                fill()
            else:
                messagebox.showerror("Could not import", message, parent=win)

        buttons = tk.Frame(win, bg=PAPER)
        buttons.pack(fill="x", padx=20, pady=14)
        make_button(buttons, "Restore selected backup", do_restore, "danger", font=("Segoe UI Semibold", 10),
                    padx=16, pady=8).pack(side="left")
        make_button(buttons, "Save a copy…", do_export, padx=12, pady=8).pack(side="left", padx=(8, 0))
        make_button(buttons, "Import a file…", do_import, padx=12, pady=8).pack(side="left", padx=(8, 0))
        make_button(buttons, "Close", win.destroy, padx=16, pady=8).pack(side="right")
        fill()
        win.grab_set()

    def open_url(self, url):
        self.log("Opening %s" % url, "dim")
        webbrowser.open(url)

    def open_file(self, path):
        try:
            os.startfile(path)
        except OSError as error:
            self.log("Could not open %s: %s" % (path, error), "bad")

    def on_close(self):
        if self.closing:
            return
        s = self.snap
        anything_running = s is not None and bool(s["web"]["pids"] or s["db"]["pids"])
        if anything_running and not self.busy:
            answer = messagebox.askyesnocancel(
                "Close the panel",
                "Apache or MySQL is still running.\n\n"
                "Yes: stop them, then close.\n"
                "No: leave them running and close.")
            if answer is None:
                return
            if answer:
                self.closing = True
                self.busy_jobs += 1
                self.busy = True
                self.refresh_buttons()
                self.jobs.put((self.backend.stop_all, False))
                self.jobs.put((lambda: self.ui_queue.put(("call", self.root.destroy)), False))
                return
        self.root.destroy()


def enable_sharp_text():
    try:
        import ctypes
        ctypes.windll.shcore.SetProcessDpiAwareness(1)
    except Exception:
        pass


def main():
    enable_sharp_text()
    root = tk.Tk()
    try:
        App(root, load_settings())
    except SystemExit:
        root.destroy()
        return
    root.mainloop()


if __name__ == "__main__":
    try:
        main()
    except Exception:
        with open(CRASH_LOG, "a", encoding="utf-8") as handle:
            handle.write(time.strftime("%Y-%m-%d %H:%M:%S\n") + traceback.format_exc() + "\n")
        try:
            messagebox.showerror("Backend Panel", "The panel hit an error. Details were saved to:\n" + CRASH_LOG)
        except Exception:
            pass
        sys.exit(1)
