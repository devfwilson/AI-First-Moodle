import { test, expect } from '@playwright/test';
import { getConfig, readSeed } from '../src/config';
import { inspectQuiz, runInspect } from '../src/moodle-cli';
import { attemptIdFromUrl, loginAs, openQuiz } from '../src/pages/quiz';

/**
 * Flujos 1, 2, 3 y 5 del scope, en un solo login de profesor:
 * configurar el examen, banco + ranura aleatoria, y vista previa.
 */
test.describe('Scope 01, 02, 03 y 05 — setup, banco y vista previa', () => {
  test('el examen, el banco y la vista previa coinciden con lo sembrado', async ({ page }) => {
    const seed = readSeed();
    const { moodleUrl } = getConfig();

    await loginAs(page, seed.teacher.username, seed.teacher.password);

    await page.goto(`${moodleUrl}/course/modedit.php?update=${seed.demoQuiz.cmid}`);
    await page.waitForLoadState('domcontentloaded');

    const number = page.locator('#id_timelimit_number, input[name="timelimit[number]"]').first();
    const unit = page.locator('#id_timelimit_timeunit, select[name="timelimit[timeunit]"]').first();
    await expect(number).toHaveCount(1);
    expect(Number(await number.inputValue()) * Number(await unit.inputValue())).toBe(seed.timelimitSeconds);
    await expect(page.locator('#id_attempts').first()).toHaveValue(String(seed.demoQuiz.attemptsAllowed));
    await expect(page.locator('#id_grademethod').first()).toHaveValue(String(seed.demoQuiz.gradeMethod));

    const storedDemo = inspectQuiz(seed.demoQuiz.id);
    expect(storedDemo, 'el examen debe existir en la base de datos').toBeTruthy();
    expect(storedDemo!.timeLimit).toBe(seed.timelimitSeconds);
    expect(storedDemo!.attemptsAllowed).toBe(seed.demoQuiz.attemptsAllowed);
    expect(storedDemo!.gradeMethod).toBe(seed.demoQuiz.gradeMethod);
    expect(storedDemo!.overdueHandling).toBe(seed.demoQuiz.overdueHandling);

    const types = new Set(seed.questionBank.map((q) => q.qtype));
    for (const expected of ['truefalse', 'essay', 'multichoice', 'shortanswer', 'numerical', 'match']) {
      expect(types.has(expected), `falta el tipo "${expected}" en el banco`).toBeTruthy();
    }

    const locked = inspectQuiz(seed.passwordQuiz.id);
    expect(locked, 'el examen restringido debe existir').toBeTruthy();
    expect(locked!.slots.length).toBe(seed.passwordQuiz.slots.length);
    expect(locked!.slots.filter((s) => s.kind === 'question').length).toBe(
      seed.passwordQuiz.slots.filter((s) => s.kind === 'bank').length,
    );
    expect(
      locked!.slots.filter((s) => s.kind === 'random').length,
      'el flujo 3 exige al menos una ranura aleatoria, no solo preguntas fijas',
    ).toBeGreaterThanOrEqual(1);
    expect(locked!.slots.reduce((acc, s) => acc + s.maxMark, 0)).toBeCloseTo(
      seed.passwordQuiz.expectedRawScore,
      2,
    );

    await page.goto(`${moodleUrl}/question/edit.php?cmid=${seed.demoQuiz.cmid}`);
    await page.waitForLoadState('domcontentloaded');
    for (const q of seed.questionBank) {
      await expect(
        page.getByText(q.name, { exact: false }).first(),
        `la pregunta "${q.name}" debería estar listada en el banco`,
      ).toBeVisible({ timeout: 15_000 });
    }

    await openQuiz(page, seed.demoQuiz.url);
    const preview = page
      .getByRole('link', { name: /vista previa|preview/i })
      .or(page.getByRole('button', { name: /vista previa|preview/i }))
      .or(page.locator('a[href*="startattempt.php"], a[href*="attempt.php"]'));
    await expect(preview.first()).toBeVisible({ timeout: 20_000 });
    await preview.first().click();

    const start = page.getByRole('button', { name: /empezar|start|intento|attempt|continuar|continue/i });
    if (await start.first().waitFor({ state: 'visible', timeout: 8_000 }).then(() => true).catch(() => false)) {
      await start.first().click();
    }
    const dialogue = page.locator('.moodle-dialogue-base[aria-hidden="false"], .modal.show');
    if (await dialogue.first().waitFor({ state: 'visible', timeout: 3_000 }).then(() => true).catch(() => false)) {
      await dialogue.first().locator('button[type="submit"], input[type="submit"], .btn-primary').last().click();
    }

    await expect(page.locator('.que').first()).toBeVisible({ timeout: 45_000 });
    const attemptId = attemptIdFromUrl(page.url());
    expect(attemptId, 'la URL del intento de vista previa debe traer su id').toBeTruthy();

    const attempt = runInspect().attempts.find((a) => a.id === attemptId);
    expect(attempt, 'el intento de vista previa debe existir en la base de datos').toBeTruthy();
    expect(attempt!.preview, 'tiene que estar marcado como vista previa, no como intento real').toBeTruthy();
    expect(attempt!.username).toBe(seed.teacher.username);
  });
});
