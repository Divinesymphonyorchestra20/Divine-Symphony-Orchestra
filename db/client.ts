import "server-only";
import { X509Certificate } from "node:crypto";
import { rootCertificates } from "node:tls";
import { Pool, type PoolClient, type PoolConfig, type QueryResultRow } from "pg";
import { drizzle } from "drizzle-orm/node-postgres";
import { schema } from "./schema";

let pool: Pool | undefined;

const LOOPBACK_HOSTS = new Set(["localhost", "127.0.0.1", "::1", "[::1]"]);

export function isDatabaseConfigured() {
  return Boolean(process.env.DATABASE_URL || process.env.POSTGRES_URL);
}

/**
 * TLS settings for the connection.
 * - Remote databases (Supabase) always use verified TLS with SUPABASE_CA_CERT.
 * - DATABASE_SSL=disable is honoured only for a loopback host and never on Vercel,
 *   so a misconfigured deployment cannot silently send credentials in clear text.
 */
function tlsOptions(connectionUrl: URL): PoolConfig["ssl"] {
  const loopback = LOOPBACK_HOSTS.has(connectionUrl.hostname);
  if (process.env.DATABASE_SSL === "disable") {
    if (!loopback || process.env.VERCEL) {
      throw new Error("DATABASE_SSL=disable is only allowed for a local database on this machine.");
    }
    return false;
  }

  const ca = process.env.SUPABASE_CA_CERT?.trim();
  if (!ca) throw new Error("SUPABASE_CA_CERT is missing from this deployment environment.");

  let certificate: X509Certificate;
  try {
    certificate = new X509Certificate(ca);
  } catch {
    throw new Error("SUPABASE_CA_CERT is not a valid PEM-encoded X.509 certificate.");
  }
  if (!certificate.ca) throw new Error("SUPABASE_CA_CERT is valid PEM, but it is not a CA certificate.");
  if (Date.parse(certificate.validTo) < Date.now()) console.error("SUPABASE_CA_CERT has expired; database connections will fail.");

  // Keep Node's standard public roots and add the Supabase CA.
  return { ca: [...rootCertificates, ca].join("\n"), rejectUnauthorized: true };
}

function getPool() {
  if (pool) return pool;

  const rawConnectionString = process.env.DATABASE_URL ?? process.env.POSTGRES_URL;
  if (!rawConnectionString) {
    throw new Error("The DSO database is not configured. Set DATABASE_URL or POSTGRES_URL.");
  }

  const connectionUrl = new URL(rawConnectionString);
  for (const key of ["sslmode", "sslrootcert", "sslcert", "sslkey", "uselibpqcompat"]) {
    connectionUrl.searchParams.delete(key);
  }

  const configuredMax = Number(process.env.DATABASE_POOL_MAX);
  pool = new Pool({
    connectionString: connectionUrl.toString(),
    // One connection per serverless instance keeps Supabase's pooler within limits.
    max: Number.isInteger(configuredMax) && configuredMax > 0 && configuredMax <= 20 ? configuredMax : 1,
    idleTimeoutMillis: 20_000,
    connectionTimeoutMillis: 10_000,
    // Stop runaway queries from holding the only connection.
    statement_timeout: 15_000,
    query_timeout: 20_000,
    idle_in_transaction_session_timeout: 30_000,
    application_name: "dso-website",
    ssl: tlsOptions(connectionUrl),
  });
  pool.on("error", error => console.error("DSO database pool error", { code: (error as { code?: string }).code ?? "unknown" }));

  return pool;
}

export async function withDatabaseTransaction<T>(work: (client: PoolClient) => Promise<T>): Promise<T> {
  const client = await getPool().connect();
  try {
    await client.query("BEGIN");
    const result = await work(client);
    await client.query("COMMIT");
    return result;
  } catch (error) {
    await client.query("ROLLBACK").catch(() => undefined);
    throw error;
  } finally {
    client.release();
  }
}

export function getDatabase() {
  return drizzle(getPool(), { schema });
}

export async function queryDatabase<T extends QueryResultRow = QueryResultRow>(text: string, values: unknown[] = []) {
  return getPool().query<T>(text, values);
}

/** True for "relation/column does not exist" errors (a migration has not been applied yet). */
export function isMissingSchemaError(error: unknown) {
  const code = (error as { code?: string } | null)?.code;
  return code === "42P01" || code === "42703" || code === "42883";
}
