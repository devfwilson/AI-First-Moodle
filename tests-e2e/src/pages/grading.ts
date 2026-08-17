import type { Page, expect as ExpectType } from '@playwright/test';
import { getConfig } from '../config';

type Expect = typeof ExpectType;

/**
 * Opens manual grading for the demo quiz and drives the Gemini panel.
 */
export async function teacherGradeEssayWithAi(
  page: Page,
  expect: Expect,
  opts: {
    courseId: number;
    quizCmid: number;
    geminiConfigured: boolean;
    /**
     * Revisión del intento concreto que hay que calificar.
     *
     * Sin esto se califica "el primer ensayo pendiente de la lista", que con
     * varios intentos sin corregir es un orden que no controlamos. El Cambio 4
     * necesita que se corrija justamente el intento tardío: es al corregirlo
     * cuando su descuento pendiente pasa a aplicarse sobre la nota.
     */
    reviewUrl?: string;
    /**
     * Ranura de la pregunta de ensayo dentro del intento (la publica el seeder).
     *
     * Junto con `reviewUrl` permite entrar directo a comment.php, que es donde
     * el plugin inyecta el panel. Sin ella se cae a la lista de calificación.
     */
    essaySlot?: number;
  },
): Promise<'applied' | 'panel-only-skip'> {
  await assertFocusAlert(page, expect, opts.quizCmid);

  // Ruta preferente: pantalla de calificación manual DEL INTENTO CONCRETO.
  //
  // Antes se abría la revisión y se pulsaba "Escribir comentario o corregir la
  // calificación". Dos motivos por los que eso no podía funcionar:
  //
  //   1. Ese enlace abre una VENTANA EMERGENTE. El control se queda en la
  //      pestaña original y el panel de IA acaba en la otra, invisible para el
  //      test.
  //   2. El panel solo se inyecta en los pagetypes `mod-quiz-report` y
  //      `mod-quiz-comment` (local_quiz_tools\hook_callbacks). En
  //      `mod-quiz-review` no existe, así que esperarlo ahí es esperar en vano.
  //
  // Navegando por URL a comment.php se evitan las dos cosas y además se elige
  // el intento a dedo, que es lo que el Cambio 4 necesita: al corregir el
  // intento tardío es cuando su descuento pendiente pasa a aplicarse.
  const attemptId = opts.reviewUrl ? Number(opts.reviewUrl.match(/attempt=(\d+)/)?.[1]) : NaN;
  const canTargetAttempt = Number.isFinite(attemptId) && !!opts.essaySlot;

  if (canTargetAttempt) {
    await gotoCommentScreen(page, attemptId, opts.essaySlot!);
  } else {
    await gotoGradingList(page, opts.quizCmid);
  }

  // Si el panel no está, se prueba la otra ruta antes de rendirse: las dos
  // llevan a una pantalla donde el plugin sí inyecta, así que una de las dos
  // tiene que servir.
  let aiPanel = page.locator('.local-quiz-tools-ai').first();
  if (!(await aiPanel.isVisible({ timeout: 5000 }).catch(() => false))) {
    if (canTargetAttempt) {
      await gotoGradingList(page, opts.quizCmid);
    } else if (Number.isFinite(attemptId)) {
      await gotoCommentScreen(page, attemptId, opts.essaySlot ?? 1);
    }
  }

  aiPanel = page.locator('.local-quiz-tools-ai').first();
  await expect(aiPanel).toBeVisible({ timeout: 45_000 });

  if (!opts.geminiConfigured) {
    return 'panel-only-skip';
  }

  return await applyAiSuggestion(page, aiPanel);
}

/**
 * Pantalla de calificación manual del core para un intento y ranura concretos.
 *
 * `mod-quiz-comment` es uno de los dos pagetypes donde local_quiz_tools inyecta
 * el asistente de IA, y llegar por URL evita la ventana emergente del enlace
 * equivalente de la revisión.
 */
async function gotoCommentScreen(page: Page, attemptId: number, slot: number): Promise<void> {
  const { moodleUrl } = getConfig();
  await page.goto(`${moodleUrl}/mod/quiz/comment.php?attempt=${attemptId}&slot=${slot}`);
  await page.waitForLoadState('domcontentloaded');
}

/**
 * Ruta alternativa: informe de calificación manual (`mode=grading`) → ensayo.
 *
 * Es el otro pagetype con panel (`mod-quiz-report`). Se usa cuando no se sabe
 * qué intento corregir, y como respaldo si comment.php no trajera el panel.
 */
async function gotoGradingList(page: Page, quizCmid: number): Promise<void> {
  const { moodleUrl } = getConfig();
  await page.goto(`${moodleUrl}/mod/quiz/report.php?id=${quizCmid}&mode=grading`);
  await page.waitForLoadState('domcontentloaded');

  // Preferir enlace directo a la pregunta essay / needs grading.
  const candidates = [
    page.getByRole('link', { name: /essay|ensayo/i }),
    page.locator('a[href*="mode=grading"][href*="slot="]'),
    page.getByRole('link', { name: /calificar|grade/i }),
  ];
  for (const loc of candidates) {
    if (await loc.first().isVisible({ timeout: 4000 }).catch(() => false)) {
      await loc.first().click();
      await page.waitForLoadState('domcontentloaded');
      break;
    }
  }
}

/**
 * Texto de estado del panel de IA.
 *
 * Cuando la sugerencia no llega, el test anota un skip: sin esto el motivo real
 * (sin key, cuota agotada, error HTTP) se perdía y el skip parecía arbitrario.
 */
export async function readAiStatus(page: Page): Promise<string> {
  const status = page.locator('.local-quiz-tools-ai .local-quiz-tools-ai-status').first();
  if ((await status.count()) === 0) {
    return 'sin panel de estado';
  }
  return ((await status.textContent().catch(() => '')) || '').replace(/\s+/g, ' ').trim();
}

async function assertFocusAlert(page: Page, expect: Expect, quizCmid: number): Promise<void> {
  const { moodleUrl } = getConfig();
  await page.goto(`${moodleUrl}/mod/quiz/report.php?id=${quizCmid}&mode=overview`);
  await page.waitForLoadState('domcontentloaded');

  const showReport = page.getByRole('button', { name: /mostrar informe|show report/i });
  if (await showReport.first().isVisible({ timeout: 3000 }).catch(() => false)) {
    await showReport.first().click();
    await page.waitForLoadState('domcontentloaded');
  }

  const focusMarker = page.locator(
    '.local-quiz-tools-focus-flag, .local-quiz-tools-focus-over, .local-quiz-tools-focus-alert, .local-quiz-tools-focus-cell, .local-quiz-tools-focus-header',
  );
  try {
    await expect(focusMarker.first()).toBeVisible({ timeout: 25_000 });
  } catch {
    const review = page.locator('a[href*="review.php?attempt="]').first();
    await expect(review).toBeVisible({ timeout: 15_000 });
    await review.click();
    await page.waitForLoadState('domcontentloaded');
    await expect(
      page.locator('.local-quiz-tools-focus-row, .local-quiz-tools-focus-flag, .local-quiz-tools-focus-over').first(),
    ).toBeVisible({ timeout: 20_000 });
  }
}

async function applyAiSuggestion(
  page: Page,
  aiPanel: ReturnType<Page['locator']>,
): Promise<'applied' | 'panel-only-skip'> {
  const applyMark = aiPanel.getByRole('button', { name: /aplicar nota|apply mark/i });
  const suggestBtn = aiPanel.locator('button.local-quiz-tools-ai-btn');
  const status = aiPanel.locator('.local-quiz-tools-ai-status');

  const deadline = Date.now() + 90_000;
  while (Date.now() < deadline) {
    if (await applyMark.isVisible().catch(() => false)) {
      break;
    }
    const statusText = ((await status.textContent().catch(() => '')) || '').trim();
    if (/no se pudo|could not|error|HTTP|API|key/i.test(statusText)) {
      if (await suggestBtn.isVisible().catch(() => false)) {
        await suggestBtn.click();
        await page.waitForTimeout(2500);
        continue;
      }
      return 'panel-only-skip';
    }
    await page.waitForTimeout(2000);
  }

  if (!(await applyMark.isVisible().catch(() => false))) {
    // Último intento: forzar regeneración.
    if (await suggestBtn.isVisible().catch(() => false)) {
      await suggestBtn.click();
      try {
        await applyMark.waitFor({ state: 'visible', timeout: 60_000 });
      } catch {
        return 'panel-only-skip';
      }
    } else {
      return 'panel-only-skip';
    }
  }

  await applyMark.click();
  const applyFb = aiPanel.getByRole('button', { name: /aplicar.*feedback|apply feedback/i });
  if (await applyFb.isVisible({ timeout: 3000 }).catch(() => false)) {
    await applyFb.click();
  }

  const save = page.getByRole('button', { name: /guardar|save/i }).first();
  if (await save.isVisible({ timeout: 5000 }).catch(() => false)) {
    await save.click();
    await page.waitForLoadState('domcontentloaded');
  }

  return 'applied';
}

/**
 * Califica a mano la pregunta de ensayo de un intento concreto.
 *
 * POR QUÉ EXISTE, HABIENDO YA UN CAMINO CON IA: la sugerencia de Gemini es una
 * llamada a un servicio externo, y cuando falla el helper de arriba devuelve
 * 'panel-only-skip' — correcto para el Cambio 1, que no puede fallar la suite
 * por una API caída, pero deja el ensayo SIN CALIFICAR. Y sin nota no hay nada
 * sobre lo que aplicar la penalización del Cambio 4, así que su verificación
 * quedaba colgando de que Gemini respondiera.
 *
 * Esta ruta no depende de nadie: abre la pantalla de calificación manual del
 * core (`comment.php`), escribe la nota y guarda. Además es cobertura directa
 * del flujo 10 del scope ("profesor: calificar manualmente el ensayo").
 *
 * @param opts.attemptId intento a calificar
 * @param opts.slot ranura de la pregunta de ensayo (la publica el seeder)
 * @param opts.mark nota a poner
 * @param opts.maxMark nota máxima de la pregunta
 */
export async function teacherGradeEssayManually(
  page: Page,
  opts: { attemptId: number; slot: number; mark: number; maxMark: number; comment?: string },
): Promise<void> {
  const { moodleUrl } = getConfig();

  // Se navega por URL en vez de pulsar "Escribir comentario o corregir la
  // calificación" en la revisión: ese enlace abre una ventana emergente y el
  // control se quedaría en la pestaña original.
  await page.goto(
    `${moodleUrl}/mod/quiz/comment.php?attempt=${opts.attemptId}&slot=${opts.slot}`,
  );
  await page.waitForLoadState('domcontentloaded');

  // El nombre del campo lleva el prefijo del question usage (q<usage>:<slot>_-mark),
  // que no conocemos: se localiza por el sufijo, que sí es estable.
  const markInput = page.locator('input[name$="-mark"]').first();
  await markInput.waitFor({ state: 'visible', timeout: 20_000 });
  await markInput.fill(String(opts.mark));

  if (opts.comment) {
    const editor = page.frameLocator('iframe[id$="_ifr"], .tox-edit-area iframe').first();
    const body = editor.locator('body');
    if (await body.count().then((c) => c > 0).catch(() => false)) {
      await body.click();
      await body.fill(opts.comment);
    } else {
      const area = page.locator('textarea[name$="-comment"], textarea[id$="comment"]').first();
      if (await area.isVisible().catch(() => false)) {
        await area.fill(opts.comment);
      }
    }
  }

  await page
    .locator('#id_submitbutton, input[type="submit"], button[type="submit"]')
    .first()
    .click();
  await page.waitForLoadState('domcontentloaded');
}
