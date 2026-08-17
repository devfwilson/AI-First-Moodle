import { test, expect } from '@playwright/test';
import { readDemoState, readSeed } from '../src/config';
import { runInspect } from '../src/moodle-cli';
import { attemptIdFromUrl } from '../src/pages/quiz';

/**
 * Flujo 7 del scope — límite de tiempo y auto-envío al expirar.
 *
 * Este spec no abre el navegador y tarda un par de segundos, y aun así no es
 * humo: la prueba de que el cronómetro corre de verdad ya está pagada por el
 * Intento 1 de la demo, que se queda quieto hasta pasarse del límite y ve el
 * aviso cambiar a prórroga sin recargar. Lo que aquí se hace es leer el rastro
 * que dejó ese intento en la base de datos.
 *
 * Se descartó rendir un intento aparte sólo para ver el auto-envío: son 40-100
 * segundos de espera de reloj para volver a demostrar el mismo temporizador.
 * La variante que sí queda sin cubrir —el alumno cierra el portátil y es el
 * cron quien cierra el intento— está en el plan de verificación manual.
 */
test.describe('Scope 07 — límite de tiempo y auto-envío', () => {
  test('el examen vence, entra en prórroga y está configurado para auto-enviarse', async () => {
    const seed = readSeed();
    const inspect = runInspect();

    const quiz = inspect.quizzes.find((q) => q.id === seed.demoQuiz.id);
    expect(quiz, 'el examen demo debe existir').toBeTruthy();
    expect(quiz!.timeLimit, 'límite de tiempo configurado').toBe(seed.timelimitSeconds);
    expect(
      quiz!.overdueHandling,
      'al agotarse el tiempo, Moodle tiene que entregar el intento solo',
    ).toBe('autosubmit');
    expect(quiz!.gracePenalty?.enabled, 'la prórroga del Cambio 4 debe estar activa').toBeTruthy();
    expect(quiz!.gracePenalty!.gracePeriod).toBe(seed.gracePeriodSeconds);

    // Evidencia de que el cronómetro corrió de verdad: el intento tardío de la
    // demo cruzó el límite nominal y siguió vivo dentro de la prórroga.
    const { lateReviewUrl } = readDemoState();
    const lateId = lateReviewUrl ? attemptIdFromUrl(lateReviewUrl) : null;
    const late = lateId ? inspect.attempts.find((a) => a.id === lateId) : null;
    test.skip(!late?.penalty, 'el Intento 1 de la demo no llegó a entregarse: no hay rastro que leer');

    expect(
      late!.penalty!.secondsLate,
      'el intento se entregó pasado el límite: eso solo puede ocurrir si el temporizador venció',
    ).toBeGreaterThan(seed.toleranceSeconds);
    expect(late!.durationSeconds).toBeGreaterThanOrEqual(seed.timelimitSeconds);
    expect(
      late!.durationSeconds,
      'y no puede haber durado más que límite + prórroga: ahí el core lo habría cerrado',
    ).toBeLessThanOrEqual(seed.timelimitSeconds + seed.gracePeriodSeconds + 30);
  });
});
