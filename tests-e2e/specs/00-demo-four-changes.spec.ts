import { test, expect } from '@playwright/test';
import { readDemoState, readSeed, writeDemoState } from '../src/config';
import {
  readAiStatus,
  teacherGradeEssayManually,
  teacherGradeEssayWithAi,
} from '../src/pages/grading';
import {
  GRACE_NOTICE,
  answerEssay,
  answerTrueFalse,
  attemptIdFromUrl,
  getGraceNoticeState,
  isTimerFlaggedAsGrace,
  loginAs,
  openQuiz,
  readPenaltyBreakdown,
  readReviewPenaltyState,
  simulateFocusLosses,
  startAttempt,
  submitAttempt,
  goToNextPage,
  waitForGraceState,
  waitPastNominalLimit,
} from '../src/pages/quiz';
import { runInspect } from '../src/moodle-cli';
import { waitForWebhookDelivery } from '../src/webhook';

/**
 * Spec narrativo: los 4 cambios del mes en dos recorridos (alumno + profesor).
 *
 * Un login por rol, no uno por aserción: el mismo comportamiento de antes,
 * sin repetir arranques de sesión que no aportan cobertura.
 */
test.describe.serial('Demo — 4 cambios del mes', () => {
  test('Alumno: infractor (foco, prórroga, webhook) y modelo (a tiempo)', async ({ page }) => {
    test.setTimeout(4 * 60 * 1000);
    const seed = readSeed();

    await loginAs(page, seed.student.username, seed.student.password);
    await openQuiz(page, seed.demoQuiz.url);

    const startedAt = Date.now();
    await startAttempt(page);

    await expect(page.locator(GRACE_NOTICE)).toHaveAttribute('data-gracepenalty-state', 'normal');
    await expect(page.locator(GRACE_NOTICE)).toContainText(/%/);

    await simulateFocusLosses(page, 4);
    await expect(page.locator('#local-quiz-tools-focus-badge')).toContainText(/[4-9]/);

    await answerTrueFalse(page, 'Verdadero');
    await goToNextPage(page);
    await answerEssay(
      page,
      'Un algoritmo es un conjunto finito de pasos que transforma una entrada en una salida mediante un proceso definido.',
    );

    await waitPastNominalLimit(page, {
      timeLimitSeconds: seed.timelimitSeconds,
      toleranceSeconds: seed.toleranceSeconds,
      graceSeconds: seed.gracePeriodSeconds,
      startedAt,
    });

    await waitForGraceState(page, 'grace');
    expect(await getGraceNoticeState(page)).toBe('grace');
    expect(await isTimerFlaggedAsGrace(page)).toBeTruthy();

    const reviewUrl = await submitAttempt(page);
    writeDemoState({ lateReviewUrl: reviewUrl });

    const delivery = await waitForWebhookDelivery({
      studentUsername: seed.student.username,
      quizNameIncludes: seed.demoQuiz.name,
    });
    expect(delivery.payload.student?.username).toBe(seed.student.username);

    const attemptId = attemptIdFromUrl(reviewUrl);
    expect(attemptId, 'la URL de revisión debe traer el id del intento').toBeTruthy();

    const attempt = runInspect().attempts.find((a) => a.id === attemptId);
    expect(attempt, 'el intento debe existir en la base de datos').toBeTruthy();
    expect(attempt!.state).toBe('finished');
    expect(
      attempt!.focusLosses,
      'local_quiz_tools_focus debe guardar las pérdidas de foco del intento',
    ).toBeGreaterThanOrEqual(4);
    expect(
      attempt!.webhookLogs.length,
      'cada envío del webhook tiene que dejar una fila en local_quiz_tools_wh_logs',
    ).toBeGreaterThan(0);
    expect(
      attempt!.webhookLogs.some((l) => l.status === 'success' && l.httpCode >= 200 && l.httpCode < 300),
      `ningún envío quedó registrado como correcto: ${JSON.stringify(attempt!.webhookLogs)}`,
    ).toBeTruthy();
    expect(
      attempt!.penalty,
      'quizaccess_gracepenalty_att debe registrar la entrega tardía',
    ).toBeTruthy();
    expect(attempt!.penalty!.secondsLate).toBeGreaterThan(seed.toleranceSeconds);

    const lateState = await readReviewPenaltyState(page, { expectNotice: true });
    expect(lateState, 'la revisión debe avisar del retraso dentro de la prórroga').not.toBeNull();
    await expect(page.locator('.quizaccess-gracepenalty-notice')).toContainText(/%/);

    await openQuiz(page, seed.demoQuiz.url);
    await startAttempt(page);
    await answerTrueFalse(page, 'Verdadero');
    await goToNextPage(page);
    await answerEssay(
      page,
      'Algoritmo: secuencia ordenada de operaciones que, dada una entrada, produce una salida correcta.',
    );
    expect(await getGraceNoticeState(page)).toBe('normal');
    await submitAttempt(page);

    const badge = page.locator('#local-quiz-tools-focus-badge');
    if (await badge.waitFor({ state: 'visible', timeout: 2_000 }).then(() => true).catch(() => false)) {
      await expect(badge).toContainText(/0/);
    }
    expect(await readReviewPenaltyState(page)).toBeNull();
  });

  test('Profesor: alerta de foco, IA, corrección manual y descuento aplicado', async ({ page }) => {
    test.setTimeout(4 * 60 * 1000);
    const { lateReviewUrl } = readDemoState();
    test.skip(!lateReviewUrl, 'depende del intento tardío del alumno');
    const seed = readSeed();

    await loginAs(page, seed.teacher.username, seed.teacher.password);

    const result = await teacherGradeEssayWithAi(page, expect, {
      courseId: seed.course.id,
      quizCmid: seed.demoQuiz.cmid,
      geminiConfigured: seed.gemini.configured && !seed.gemini.willSkipLiveCall,
      reviewUrl: lateReviewUrl || undefined,
      essaySlot: seed.demoQuiz.essaySlot,
    });

    if (result === 'panel-only-skip') {
      test.info().annotations.push({
        type: 'note',
        description: `Panel IA visible, sugerencia no aplicada. Estado del panel: "${await readAiStatus(page)}"`,
      });
    } else {
      expect(result).toBe('applied');
    }

    const attemptId = Number(lateReviewUrl!.match(/attempt=(\d+)/)?.[1]);
    expect(Number.isFinite(attemptId), 'no se pudo deducir el intento de la URL de revisión').toBeTruthy();

    await teacherGradeEssayManually(page, {
      attemptId,
      slot: seed.demoQuiz.essaySlot,
      mark: 4,
      maxMark: 5,
      comment: 'Define entrada, proceso y salida. Falta algo de precisión en el cierre.',
    });

    await page.goto(lateReviewUrl!);
    await page.waitForLoadState('domcontentloaded');
    await expect(page.locator('body')).not.toContainText(/sin calificar a[úu]n/i);
    writeDemoState({ essayGraded: true });

    expect(
      await readReviewPenaltyState(page, { expectNotice: true }),
      'tras corregir el ensayo, el descuento debe estar aplicado',
    ).toBe('applied');

    const breakdown = await readPenaltyBreakdown(page);
    expect(breakdown, 'el desglose debe traer nota bruta, porcentaje y nota final').not.toBeNull();
    expect(breakdown!.percent).toBeGreaterThan(0);
    expect(breakdown!.final).toBeLessThan(breakdown!.raw);
    expect(breakdown!.final).toBeCloseTo(breakdown!.raw * (1 - breakdown!.percent / 100), 2);

    const inspectAttempt = runInspect().attempts.find((a) => a.id === attemptId);
    expect(inspectAttempt?.penalty, 'debe existir la fila de penalización del intento').toBeTruthy();
    expect(inspectAttempt!.penalty!.applied, 'la bitácora debe marcar el descuento como aplicado').toBeTruthy();
    expect(inspectAttempt!.penalty!.penaltyPercent).toBeCloseTo(breakdown!.percent, 2);
    expect(inspectAttempt!.penalty!.rawSumGrades, 'la bitácora debe guardar la nota bruta').toBeGreaterThan(0);
    expect(
      inspectAttempt!.penalty!.penalizedSumGrades,
      'la bitácora debe guardar la nota ya penalizada',
    ).toBeCloseTo(
      inspectAttempt!.penalty!.rawSumGrades! * (1 - inspectAttempt!.penalty!.penaltyPercent / 100),
      2,
    );
    // Misma escala que quiz_attempts.sumgrades; el cartel de revisión va reescalado.
    expect(
      inspectAttempt!.sumGrades,
      'quiz_attempts.sumgrades tiene que ser la nota YA penalizada',
    ).toBeCloseTo(inspectAttempt!.penalty!.penalizedSumGrades!, 2);
  });
});
