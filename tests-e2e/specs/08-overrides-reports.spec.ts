import { test, expect, type Page } from '@playwright/test';
import { getConfig, readSeed } from '../src/config';
import { runInspect } from '../src/moodle-cli';
import { loginAs } from '../src/pages/quiz';

/**
 * Flujo 11: anulación del examen e informe de respuestas, en un login.
 */
test.describe('Scope 11 — anulaciones e informes', () => {
  test('anulación de examen para un alumno e informe de respuestas', async ({ page }) => {
    const seed = readSeed();
    const { moodleUrl } = getConfig();
    const extraAttempts = seed.demoQuiz.attemptsAllowed + 2;

    await loginAs(page, seed.teacher.username, seed.teacher.password);

    await page.goto(`${moodleUrl}/mod/quiz/overrideedit.php?cmid=${seed.demoQuiz.cmid}&action=adduser`);
    await page.waitForLoadState('domcontentloaded');
    await pickOverrideUser(page, seed.student.fullname);
    await page.locator('#id_attempts, select[name="attempts"]').first().selectOption(String(extraAttempts));
    await page.locator('#id_submitbutton, input[name="submitbutton"]').first().click();
    await page.waitForLoadState('domcontentloaded');

    await expect(page).toHaveURL(/overrides\.php/);
    const override = runInspect().overrides.find(
      (o) => o.quizId === seed.demoQuiz.id && o.username === seed.student.username,
    );
    expect(override, 'debe existir una fila en quiz_overrides para el alumno').toBeTruthy();
    expect(override!.attempts, 'con el número de intentos que se pidió').toBe(extraAttempts);

    await page.goto(`${moodleUrl}/mod/quiz/report.php?id=${seed.passwordQuiz.cmid}&mode=responses`);
    await page.waitForLoadState('domcontentloaded');

    const showReport = page.getByRole('button', { name: /mostrar informe|show report/i });
    if (await showReport.first().waitFor({ state: 'visible', timeout: 3_000 }).then(() => true).catch(() => false)) {
      await showReport.first().click();
      await page.waitForLoadState('domcontentloaded');
    }

    const main = page.locator('#region-main');
    await expect(main, 'el informe debe listar al alumno').toContainText(seed.student.fullname, {
      timeout: 20_000,
    });
    await expect(
      main,
      `el informe de respuestas debe mostrar lo que el alumno contestó ("${seed.passwordQuiz.answers.shortanswer}")`,
    ).toContainText(seed.passwordQuiz.answers.shortanswer, { timeout: 20_000 });
  });
});

async function pickOverrideUser(page: Page, fullname: string): Promise<void> {
  const input = page.locator('input[id^="form_autocomplete_input"]').first();

  if (await input.waitFor({ state: 'visible', timeout: 5_000 }).then(() => true).catch(() => false)) {
    await input.click();
    await input.fill(fullname.split(' ')[0]);

    const suggestion = page
      .locator('.form-autocomplete-suggestions li, [role="option"]')
      .filter({ hasText: new RegExp(fullname.split(' ')[0], 'i') })
      .first();

    if (await suggestion.waitFor({ state: 'visible', timeout: 10_000 }).then(() => true).catch(() => false)) {
      await suggestion.click();
      return;
    }
  }

  const select = page.locator('select[name="userid"], select[name="userids[]"]').first();
  if ((await select.count()) === 0) {
    throw new Error('El formulario de anulación no trae selector de usuario (ni autocomplete ni select).');
  }

  const value = await select.evaluate((el, name) => {
    const options = Array.from((el as HTMLSelectElement).options);
    const match = options.find((o) => o.textContent?.includes(name));
    if (!match) {
      return null;
    }
    (el as HTMLSelectElement).value = match.value;
    el.dispatchEvent(new Event('change', { bubbles: true }));
    return match.value;
  }, fullname);

  if (!value) {
    throw new Error(`El selector de usuario no ofrece a "${fullname}".`);
  }
}
