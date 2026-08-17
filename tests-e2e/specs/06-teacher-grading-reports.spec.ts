import { test, expect, type Page } from '@playwright/test';
import { getConfig, readDemoState, readSeed } from '../src/config';
import { runInspect } from '../src/moodle-cli';
import { attemptIdFromUrl, loginAs, readReviewPenaltyState } from '../src/pages/quiz';

/**
 * Flujo 10: informe de intentos + recalificación, en un solo login.
 */
test.describe('Scope 10 — intentos, calificación manual y recalificación', () => {
  test('el informe muestra al alumno y recalificar no pierde la penalización', async ({ page }) => {
    test.setTimeout(4 * 60 * 1000);
    const seed = readSeed();
    const { moodleUrl } = getConfig();

    const before = runInspect().attempts.filter(
      (a) => a.quizId === seed.demoQuiz.id && !a.preview && a.state === 'finished',
    );
    expect(before.length, 'la demo tiene que haber dejado intentos entregados').toBeGreaterThan(0);

    await loginAs(page, seed.teacher.username, seed.teacher.password);
    await openOverview(page, moodleUrl, seed.demoQuiz.cmid);

    await expect(
      page.locator('#region-main').getByText(seed.student.fullname, { exact: false }).first(),
      'el informe debe listar al alumno que rindió el examen',
    ).toBeVisible({ timeout: 20_000 });
    await expect(
      page.locator('table tbody').first(),
      'las filas tienen que traer notas, no solo nombres',
    ).toContainText(/\d+[.,]\d{2}/);

    await page.goto(`${moodleUrl}/mod/quiz/report.php?id=${seed.demoQuiz.cmid}&mode=grading`);
    await page.waitForLoadState('domcontentloaded');
    await expect(page.locator('#region-main')).toContainText(/ensayo|essay|calificar|grade/i, {
      timeout: 20_000,
    });

    await openOverview(page, moodleUrl, seed.demoQuiz.cmid);
    const boxes = page.locator('input[type="checkbox"][name="attemptid[]"]');
    const count = await boxes.count();
    expect(count, 'sin casillas de selección no hay recalificación masiva que lanzar').toBeGreaterThan(0);
    for (let i = 0; i < count; i++) {
      await boxes.nth(i).check({ force: true });
    }

    const regrade = page
      .locator('input[name="regrade"], button[name="regrade"]')
      .or(page.getByRole('button', { name: /volver a calificar|recalificar|regrade/i }));
    await expect(regrade.first()).toBeVisible({ timeout: 15_000 });
    await regrade.first().click();

    const confirm = page.getByRole('button', { name: /continuar|continue|sí|yes|aceptar/i });
    if (await confirm.first().waitFor({ state: 'visible', timeout: 5_000 }).then(() => true).catch(() => false)) {
      await confirm.first().click();
    }

    await page.waitForLoadState('networkidle', { timeout: 3 * 60 * 1000 });

    const after = runInspect().attempts.filter((a) => a.quizId === seed.demoQuiz.id && !a.preview);
    for (const previous of before) {
      const now = after.find((a) => a.id === previous.id);
      expect(now, `el intento ${previous.id} no puede desaparecer al recalificar`).toBeTruthy();
      if (previous.sumGrades !== null) {
        expect(
          now!.sumGrades,
          `recalificar cambió la nota del intento ${previous.id}: ${previous.sumGrades} → ${now!.sumGrades}. ` +
            'Nada del examen cambió, así que la nota tampoco debería.',
        ).toBeCloseTo(previous.sumGrades, 2);
      }
    }

    const { lateReviewUrl } = readDemoState();
    const lateId = lateReviewUrl ? attemptIdFromUrl(lateReviewUrl) : null;
    const late = lateId ? after.find((a) => a.id === lateId) : null;
    test.skip(!late?.penalty?.applied, 'no había intento penalizado y aplicado que reconciliar');

    await page.goto(lateReviewUrl!);
    await page.waitForLoadState('domcontentloaded');
    expect(
      await readReviewPenaltyState(page, { expectNotice: true }),
      'tras recalificar, el descuento por entrega en prórroga tiene que seguir aplicado',
    ).toBe('applied');
  });
});

async function openOverview(page: Page, moodleUrl: string, cmid: number): Promise<void> {
  await page.goto(`${moodleUrl}/mod/quiz/report.php?id=${cmid}&mode=overview`);
  await page.waitForLoadState('domcontentloaded');

  const showReport = page.getByRole('button', { name: /mostrar informe|show report/i });
  if (await showReport.first().waitFor({ state: 'visible', timeout: 3_000 }).then(() => true).catch(() => false)) {
    await showReport.first().click();
    await page.waitForLoadState('domcontentloaded');
  }
  await expect(page.locator('table').first()).toBeVisible({ timeout: 20_000 });
}
