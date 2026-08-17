import { runInspect } from './moodle-cli';

/**
 * Comando independiente: `npm run inspect`.
 *
 * Vuelca en JSON el estado REAL del entorno sembrado (php/inspect.php). Es la
 * herramienta de diagnóstico cuando un test falla y hay que saber si el
 * problema está en la interfaz o en los datos: si aquí el intento aparece
 * `finished` con su nota, el fallo es de la pantalla; si no, es del flujo.
 *
 * Es de solo lectura: se puede ejecutar en mitad de una revisión manual sin
 * alterar nada.
 */
const data = runInspect();
console.log(JSON.stringify(data, null, 2));

console.error('');
console.error(`Curso ${data.course.shortname} · ${data.quizzes.length} exámenes · ${data.attempts.length} intentos`);
for (const attempt of data.attempts) {
  console.error(
    `  · intento ${attempt.id} — ${attempt.quizName} — ${attempt.username}` +
      ` — ${attempt.state}${attempt.preview ? ' (vista previa)' : ''}` +
      ` — nota ${attempt.sumGrades ?? 'sin calcular'}` +
      (attempt.focusLosses ? ` — ${attempt.focusLosses} pérdidas de foco` : '') +
      (attempt.penalty ? ` — penalización ${attempt.penalty.penaltyPercent}% ${attempt.penalty.applied ? 'aplicada' : 'pendiente'}` : ''),
  );
}
console.error('');
