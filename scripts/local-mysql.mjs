#!/usr/bin/env node
// Project-only MySQL 8.4 for the Laravel backend. Leaves any other MySQL (e.g. WAMP on 3306/3307) alone.
//
//   npm run mysql:setup   create .local/mysql, databases `dso` and `dso_test`, users, backend/.env database settings
//   npm run mysql:start   run MySQL in the foreground on 127.0.0.1:3316 (Ctrl+C to stop)
//   npm run mysql:stop    shut down a MySQL started by mysql:start
//
// Uses the MySQL Server 8.4 binaries already installed on this PC (override with DSO_MYSQL_BIN).

import { existsSync, mkdirSync, readFileSync, writeFileSync, rmSync } from "node:fs";
import { randomBytes } from "node:crypto";
import { spawn, spawnSync } from "node:child_process";
import net from "node:net";
import path from "node:path";
import { fileURLToPath } from "node:url";

const root = path.resolve(path.dirname(fileURLToPath(import.meta.url)), "..");
const binDir = process.env.DSO_MYSQL_BIN || "C:\\Program Files\\MySQL\\MySQL Server 8.4\\bin";
const mysqld = path.join(binDir, process.platform === "win32" ? "mysqld.exe" : "mysqld");
const mysql = path.join(binDir, process.platform === "win32" ? "mysql.exe" : "mysql");
const dataDir = path.join(root, ".local", "mysql");
const secretsFile = path.join(root, ".local", "mysql-secrets.json");
const backendEnv = path.join(root, "backend", ".env");
const PORT = Number(process.env.DSO_MYSQL_PORT || 3316);
const DATABASE = "dso";

const serverArgs = [
  `--datadir=${dataDir}`,
  `--port=${PORT}`,
  "--bind-address=127.0.0.1",
  "--mysqlx=OFF",
  "--character-set-server=utf8mb4",
  "--collation-server=utf8mb4_0900_ai_ci",
  "--default-time-zone=+00:00",
  "--sql-mode=STRICT_ALL_TABLES,ERROR_FOR_DIVISION_BY_ZERO,NO_ENGINE_SUBSTITUTION,ONLY_FULL_GROUP_BY",
  "--local-infile=OFF",
  "--console",
];

const portOpen = () => new Promise(resolve => {
  const socket = net.connect({ host: "127.0.0.1", port: PORT });
  socket.once("connect", () => { socket.destroy(); resolve(true); });
  socket.once("error", () => resolve(false));
});

async function waitForPort(ms = 30_000) {
  const until = Date.now() + ms;
  while (Date.now() < until) {
    if (await portOpen()) return;
    await new Promise(r => setTimeout(r, 300));
  }
  throw new Error(`MySQL did not start on 127.0.0.1:${PORT}.`);
}

function secrets() {
  if (existsSync(secretsFile)) return JSON.parse(readFileSync(secretsFile, "utf8"));
  const value = {
    root: randomBytes(18).toString("hex"),
    migrator: randomBytes(18).toString("hex"),
    app: randomBytes(18).toString("hex"),
  };
  mkdirSync(path.dirname(secretsFile), { recursive: true });
  writeFileSync(secretsFile, JSON.stringify(value, null, 2), { mode: 0o600 });
  return value;
}

/** Run SQL through the mysql client, passing the password in a temporary options file (not argv). */
function runSql(sql, { user = "root", password = "", database = "" } = {}) {
  const optionsFile = path.join(root, ".local", `mysql-client-${process.pid}.cnf`);
  writeFileSync(optionsFile, `[client]\nuser=${user}\npassword=${password}\nhost=127.0.0.1\nport=${PORT}\n`, { mode: 0o600 });
  try {
    const args = [`--defaults-extra-file=${optionsFile}`, "--protocol=TCP", "--batch", "--skip-column-names"];
    if (database) args.push(database);
    const result = spawnSync(mysql, args, { input: sql, encoding: "utf8" });
    if (result.status !== 0) throw new Error((result.stderr || "mysql client failed").trim());
    return result.stdout;
  } finally {
    rmSync(optionsFile, { force: true });
  }
}

function startServer({ foreground }) {
  const child = spawn(mysqld, serverArgs, { stdio: foreground ? "inherit" : "ignore", windowsHide: true });
  child.on("error", error => { console.error(error.message); process.exit(1); });
  return child;
}

function stopServer(rootPassword) {
  try { runSql("SHUTDOWN;", { password: rootPassword }); } catch { /* already stopped */ }
}

function updateBackendEnv(values) {
  if (!existsSync(backendEnv)) throw new Error("backend/.env is missing. Run the Laravel setup first.");
  let text = readFileSync(backendEnv, "utf8");
  for (const [key, value] of Object.entries(values)) {
    const line = `${key}=${value}`;
    const pattern = new RegExp(`^#?\\s*${key}=.*$`, "m");
    text = pattern.test(text) ? text.replace(pattern, line) : text.trimEnd() + "\n" + line + "\n";
  }
  writeFileSync(backendEnv, text);
}

async function setup() {
  if (!existsSync(mysqld)) throw new Error(`MySQL server not found at ${mysqld}. Set DSO_MYSQL_BIN.`);
  if (await portOpen()) throw new Error(`Port ${PORT} is already in use. Stop it or set DSO_MYSQL_PORT.`);
  const pw = secrets();
  const fresh = !existsSync(path.join(dataDir, "mysql.ibd"));
  if (fresh) {
    mkdirSync(dataDir, { recursive: true });
    console.log("Initialising MySQL data directory in .local/mysql ...");
    const init = spawnSync(mysqld, ["--initialize-insecure", `--datadir=${dataDir}`, "--console"], { encoding: "utf8" });
    if (init.status !== 0) throw new Error(init.stderr || "mysqld --initialize failed");
  }
  const server = startServer({ foreground: false });
  try {
    await waitForPort();
    const rootPassword = fresh ? "" : pw.root;
    const q = value => value.replace(/'/g, "''");
    runSql(`
      ALTER USER 'root'@'localhost' IDENTIFIED BY '${q(pw.root)}';
      CREATE DATABASE IF NOT EXISTS ${DATABASE} CHARACTER SET utf8mb4 COLLATE utf8mb4_0900_ai_ci;
      CREATE DATABASE IF NOT EXISTS ${DATABASE}_test CHARACTER SET utf8mb4 COLLATE utf8mb4_0900_ai_ci;
      CREATE USER IF NOT EXISTS 'dso_migrator'@'127.0.0.1' IDENTIFIED BY '${q(pw.migrator)}';
      CREATE USER IF NOT EXISTS 'dso_migrator'@'localhost' IDENTIFIED BY '${q(pw.migrator)}';
      ALTER USER 'dso_migrator'@'127.0.0.1' IDENTIFIED BY '${q(pw.migrator)}';
      ALTER USER 'dso_migrator'@'localhost' IDENTIFIED BY '${q(pw.migrator)}';
      GRANT ALL PRIVILEGES ON ${DATABASE}.* TO 'dso_migrator'@'127.0.0.1', 'dso_migrator'@'localhost' WITH GRANT OPTION;
      GRANT ALL PRIVILEGES ON ${DATABASE}_test.* TO 'dso_migrator'@'127.0.0.1', 'dso_migrator'@'localhost';
      CREATE USER IF NOT EXISTS 'dso_app'@'127.0.0.1' IDENTIFIED BY '${q(pw.app)}';
      CREATE USER IF NOT EXISTS 'dso_app'@'localhost' IDENTIFIED BY '${q(pw.app)}';
      ALTER USER 'dso_app'@'127.0.0.1' IDENTIFIED BY '${q(pw.app)}';
      ALTER USER 'dso_app'@'localhost' IDENTIFIED BY '${q(pw.app)}';
      FLUSH PRIVILEGES;
    `, { password: rootPassword });
    updateBackendEnv({
      DB_CONNECTION: "mysql",
      DB_HOST: "127.0.0.1",
      DB_PORT: String(PORT),
      DB_DATABASE: DATABASE,
      DB_USERNAME: "dso_app",
      DB_PASSWORD: pw.app,
      DB_MIGRATION_USERNAME: "dso_migrator",
      DB_MIGRATION_PASSWORD: pw.migrator,
    });
    console.log(`MySQL is ready: database '${DATABASE}' on 127.0.0.1:${PORT}. backend/.env updated.`);
  } finally {
    stopServer(pw.root);
    await new Promise(resolve => server.once("exit", resolve));
  }
}

async function start() {
  if (await portOpen()) {
    console.log(`Something is already listening on 127.0.0.1:${PORT}.`);
    return;
  }
  const pw = secrets();
  const server = startServer({ foreground: true });
  const shutdown = () => { stopServer(pw.root); };
  process.on("SIGINT", shutdown);
  process.on("SIGTERM", shutdown);
  server.on("exit", code => process.exit(code ?? 0));
}

async function stop() {
  if (!(await portOpen())) { console.log("MySQL is not running."); return; }
  stopServer(secrets().root);
  console.log("MySQL shut down.");
}

const command = process.argv[2] || "start";
(command === "setup" ? setup() : command === "stop" ? stop() : start()).catch(error => {
  console.error(error instanceof Error ? error.message : error);
  process.exit(1);
});
