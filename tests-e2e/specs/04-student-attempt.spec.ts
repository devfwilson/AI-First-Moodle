import { test, expect } from '@playwright/test';
import { readSeed, writeDemoState } from '../src/config';
import { runInspect } from '../src/moodle-cli';
import {
  answerCurrentQuestion,
  attemptIdFromUrl,
  flagCurrentQuestion,
  goToQuestionSlot,
  hasQuestionMarks,
  hasRightAnswerBlock,
  loginAs,
  startAttemptWithPassword,
  submitAttempt,
} from '../src/pages/quiz';

/**
 * Flujos 4, 6, 8, 9 y 12: el alumno entra con contraseña, rinde y ve el resultado.
 *
 * La contraseña incorrecta se prueba ANTES de la correcta en el mismo recorrido
 * para no gastar un intento extra ni un segundo login.
 */
test.describe('Scope 04, 06, 08, 09 y 12 — el alumno rinde el examen restringido', () => {
  test('contraseña, responder, navegar, marcar, enviar y ver el resultado', async ({ page }) => {
    const seed = readSeed();
    const quiz = seed.passwordQuiz;

    const stored = runInspect().quizzes.find((q) => q.id === quiz.id);
    expect(stored, 'el examen restringido debe existir').toBeTruthy();
    expect(stored!.hasPassword, 'tiene que tener contraseña configurada').toBeTruthy();
    expect(stored!.timeOpen, `apertura ${quiz.opensAt}`).toBe(quiz.timeOpen);
    expect(stored!.timeClose, `cierre ${quiz.closesAt}`).toBe(quiz.timeClose);
    expect(stored!.timeClose).toBeGreaterThan(stored!.timeOpen);

    test.skip(!quiz.openNow, `hoy queda fuera de la ventana ${quiz.opensAt} – ${quiz.closesAt}`);

    await loginAs(page, seed.student.username, seed.student.password);

    const before = runInspect().attempts.filter((a) => a.quizId === quiz.id).length;
    expect(
      await startAttemptWithPassword(page, quiz.url, 'contraseña-que-no-es', 8_000),
      'con la contraseña equivocada NO se puede empezar el intento',
    ).toBeFalsy();
    await expect(page.locator('body')).toContainText(/contraseña|password|incorrect/i);
    expect(
      runInspect().attempts.filter((a) => a.quizId === quiz.id).length,
      'un acceso rechazado no puede crear un intento',
    ).toBe(before);

    expect(
      await startAttemptWithPassword(page, quiz.url, quiz.password),
      'el intento debe arrancar con la contraseña correcta',
    ).toBeTruthy();

    const attemptId = attemptIdFromUrl(page.url());
    expect(attemptId, 'la URL del intento debe traer su id').toBeTruthy();

    const seen: string[] = [];
    for (let slot = 1; slot <= quiz.slots.length; slot++) {
      const type = await answerCurrentQuestion(page, quiz.answers);
      expect(type, `la ranura ${slot} debería mostrar una pregunta reconocible`).toBeTruthy();
      seen.push(type!);

      if (slot === 2) {
        expect(await flagCurrentQuestion(page), 'la bandera no llegó a activarse').toBeTruthy();
      }
      if (slot < quiz.slots.length) {
        expect(await goToQuestionSlot(page, slot + 1), `no se pudo navegar a la ranura ${slot + 1}`).toBeTruthy();
      }
    }
    expect(seen.length).toBe(quiz.slots.length);

    expect(await goToQuestionSlot(page, 1)).toBeTruthy();
    expect(
      await page.locator('.que input:checked, .que input[type="text"]').count(),
      'al volver a la primera pregunta, la respuesta anterior debe seguir ahí',
    ).toBeGreaterThan(0);

    await goToQuestionSlot(page, quiz.slots.length);
    const reviewUrl = await submitAttempt(page);
    writeDemoState({ lockedAttemptId: attemptId! });
    expect(reviewUrl).toContain('/mod/quiz/review.php');

    expect(await hasQuestionMarks(page), 'la revisión debe mostrar la puntuación de cada pregunta').toBeTruthy();
    expect(
      await hasRightAnswerBlock(page),
      'con "Respuesta correcta" desactivada, ese bloque NO puede aparecer en la revisión',
    ).toBeFalsy();

    const inspect = runInspect();
    const attempt = inspect.attempts.find((a) => a.id === attemptId);
    expect(attempt, 'el intento debe existir').toBeTruthy();
    expect(attempt!.state, 'el intento tiene que estar entregado').toBe('finished');
    expect(
      attempt!.sumGrades,
      'todo era autocalificable y se contestó bien: la suma debe ser la máxima',
    ).toBeCloseTo(quiz.expectedRawScore, 2);
    expect(attempt!.needsGrading, 'este examen no tiene preguntas de corrección manual').toHaveLength(0);
    expect(
      attempt!.flaggedSlots,
      'question_attempts.flagged debería traer la ranura marcada durante el intento',
    ).toContain(2);

    const grade = inspect.quizGrades.find(
      (g) => g.quizId === quiz.id && g.username === seed.student.username,
    );
    expect(grade, 'el examen tiene que haber puesto nota').toBeTruthy();
    expect(grade!.grade).toBeCloseTo(quiz.expectedFinalGrade, 2);

    const storedAfter = inspect.quizzes.find((q) => q.id === quiz.id)!;
    expect(storedAfter.review.immediately.marks).toBe(seed.review.marks);
    expect(storedAfter.review.immediately.rightanswer).toBe(seed.review.rightAnswer);
    expect(storedAfter.review.open.rightanswer).toBe(false);
  });
});
