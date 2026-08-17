import { getConfig } from './config';
import { runMoodleCron } from './moodle-cli';

export type WebhookDelivery = {
  receivedAt: string;
  attemptId: string | number | null;
  payload: {
    student?: { username?: string; fullname?: string; email?: string };
    quiz?: { name?: string; id?: number };
    attempt?: { id?: number; grade?: number | null };
    finalgrade?: number | null;
  };
};

type DeliveriesResponse = {
  count: number;
  deliveries: WebhookDelivery[];
};

async function fetchDeliveries(): Promise<WebhookDelivery[]> {
  const { webhookUrl } = getConfig();
  const res = await fetch(`${webhookUrl.replace(/\/$/, '')}/deliveries`);
  if (!res.ok) {
    throw new Error(`GET /deliveries falló: HTTP ${res.status}`);
  }
  const body = (await res.json()) as DeliveriesResponse;
  return body.deliveries ?? [];
}

/**
 * Vacía el historial en memoria del receptor (lo usa el teardown).
 *
 * @returns cuántas entregas se borraron, o null si el receptor no responde.
 */
export async function purgeWebhookDeliveries(): Promise<number | null> {
  const { webhookUrl } = getConfig();
  try {
    const res = await fetch(`${webhookUrl.replace(/\/$/, '')}/deliveries`, { method: 'DELETE' });
    if (!res.ok) {
      return null;
    }
    const body = (await res.json()) as { purged?: number };
    return body.purged ?? 0;
  } catch {
    return null;
  }
}

/**
 * Número de entregas que guarda el receptor ahora mismo.
 *
 * @returns el total, o null si el receptor no responde.
 */
export async function countWebhookDeliveries(): Promise<number | null> {
  try {
    return (await fetchDeliveries()).length;
  } catch {
    return null;
  }
}

function matches(
  delivery: WebhookDelivery,
  predicate: { attemptId?: number; studentUsername?: string; quizNameIncludes?: string },
): boolean {
  const payload = delivery.payload ?? {};
  if (predicate.attemptId != null) {
    const id = Number(delivery.attemptId ?? payload.attempt?.id ?? NaN);
    if (id !== predicate.attemptId) {
      return false;
    }
  }
  if (predicate.studentUsername) {
    const u = payload.student?.username ?? '';
    if (u !== predicate.studentUsername) {
      return false;
    }
  }
  if (predicate.quizNameIncludes) {
    const name = payload.quiz?.name ?? '';
    if (!name.includes(predicate.quizNameIncludes)) {
      return false;
    }
  }
  return true;
}

/**
 * Polls the webhook receiver until a matching delivery appears.
 * Triggers Moodle cron on each attempt because Cambio 3 uses an adhoc task.
 */
export async function waitForWebhookDelivery(
  predicate: { attemptId?: number; studentUsername?: string; quizNameIncludes?: string },
  options?: { timeoutMs?: number; intervalMs?: number; runCron?: boolean },
): Promise<WebhookDelivery> {
  const cfg = getConfig();
  const timeoutMs = options?.timeoutMs ?? cfg.webhookPollTimeoutMs;
  const intervalMs = options?.intervalMs ?? cfg.webhookPollIntervalMs;
  const runCron = options?.runCron ?? true;
  const started = Date.now();
  let lastError = '';

  while (Date.now() - started < timeoutMs) {
    try {
      if (runCron) {
        runMoodleCron();
      }
      const deliveries = await fetchDeliveries();
      const hit = deliveries.find((d) => matches(d, predicate));
      if (hit) {
        return hit;
      }
      lastError = `sin match aún (${deliveries.length} deliveries en receptor)`;
    } catch (err) {
      lastError = err instanceof Error ? err.message : String(err);
    }
    await new Promise((r) => setTimeout(r, intervalMs));
  }

  throw new Error(
    `Timeout ${timeoutMs}ms esperando webhook. Último estado: ${lastError}. ` +
      `Predicate=${JSON.stringify(predicate)}`,
  );
}
