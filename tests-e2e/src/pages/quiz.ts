import type { Page } from '@playwright/test';
import { getConfig } from '../config';

export async function loginAs(page: Page, username: string, password: string): Promise<void> {
  const { moodleUrl } = getConfig();
  const base = moodleUrl.replace(/\/$/, '');

  // Login vía request HTTP (extrae logintoken). Más estable que rellenar el form
  // en Chromium cuando hay cookies/aviso o caracteres especiales en la clave.
  const loginPage = await page.request.get(`${base}/login/index.php`);
  const html = await loginPage.text();
  const tokenMatch = html.match(/name="logintoken"\s+value="([^"]+)"/);
  if (!tokenMatch) {
    throw new Error('No se encontró logintoken en /login/index.php');
  }

  const response = await page.request.post(`${base}/login/index.php`, {
    form: {
      username,
      password,
      logintoken: tokenMatch[1],
      anchor: '',
    },
    maxRedirects: 5,
  });

  const finalUrl = response.url();
  if (finalUrl.includes('/login/index.php')) {
    const body = await response.text();
    if (/acceso inválido|invalid login/i.test(body)) {
      throw new Error(`Login falló para ${username}: Acceso inválido (POST form)`);
    }
  }

  // Abrir una página autenticada para materializar cookies en el contexto.
  await page.goto(`${base}/my/`, { waitUntil: 'domcontentloaded' });
  if (page.url().includes('/login/')) {
    // Fallback UI clásico.
    await page.goto(`${base}/login/index.php`, { waitUntil: 'domcontentloaded' });
    await page.locator('#username').fill(username);
    await page.locator('#password').fill(password);
    await page.locator('#loginbtn').click();
    await page.waitForLoadState('domcontentloaded');
  }

  if (page.url().includes('change_password')) {
    await page.locator('#id_newpassword1').fill(password);
    await page.locator('#id_newpassword2').fill(password);
    await page.getByRole('button', { name: /guardar|save|changes/i }).click();
    await page.waitForLoadState('domcontentloaded');
  }

  if (page.url().includes('/login/')) {
    throw new Error(`Login falló para ${username} (url=${page.url()})`);
  }
}

export async function logout(page: Page): Promise<void> {
  const { moodleUrl } = getConfig();
  await page.goto(`${moodleUrl}/login/logout.php?sesskey=` + (await getSesskey(page)));
}

async function getSesskey(page: Page): Promise<string> {
  return page.evaluate(() => {
    const w = window as unknown as { M?: { cfg?: { sesskey?: string } } };
    return w.M?.cfg?.sesskey ?? '';
  });
}

export async function openQuiz(page: Page, quizUrl: string): Promise<void> {
  await page.goto(quizUrl);
  await page.waitForLoadState('domcontentloaded');
}

/**
 * Starts a new attempt (handles confirm / preflight screens).
 */
export async function startAttempt(page: Page): Promise<void> {
  const start = page.getByRole('button', {
    name: /reintentar|retry|intento|attempt|empezar|start|continuar|continue/i,
  });
  if (await start.first().waitFor({ state: 'visible', timeout: 8_000 }).then(() => true).catch(() => false)) {
    await start.first().click();
  }

  // El preflight (aviso de prórroga / "Reintentar") abre un modal. isVisible()
  // en Playwright 1.54 NO espera, así que hay que usar waitFor o el clic se
  // pierde y waitForURL se queda 60 s en la vista del examen.
  const dialogue = page.locator('.moodle-dialogue-base[aria-hidden="false"], .modal.show, [role="dialog"]');
  if (await dialogue.first().waitFor({ state: 'visible', timeout: 8_000 }).then(() => true).catch(() => false)) {
    const dlg = dialogue.first();
    const named = dlg.getByRole('button', { name: /comenzar|empezar|start attempt|continuar|continue/i });
    if (await named.first().waitFor({ state: 'visible', timeout: 5_000 }).then(() => true).catch(() => false)) {
      await named.first().click();
    } else {
      await dlg.locator('button.btn-primary, input.btn-primary').last().click({ timeout: 15_000 });
    }
  } else {
    const confirm = page.locator('#id_submitbutton, input[name="submitbutton"]').first();
    if (await confirm.waitFor({ state: 'visible', timeout: 3_000 }).then(() => true).catch(() => false)) {
      await confirm.click();
    }
  }

  await page.waitForURL(/\/mod\/quiz\/attempt\.php/, { timeout: 60_000, waitUntil: 'domcontentloaded' });
}

/**
 * Arranca un intento en un examen protegido por contraseña (flujo 12).
 *
 * Moodle 5 no muestra un <input> de contraseña a la vista: usa el widget
 * `passwordunmask` ("Haz click para insertar texto" / icono de editar) dentro
 * del diálogo "Comenzar intento". Buscar `input[name="quizpassword"]:visible`
 * devolvía false al instante (Playwright 1.54 ignora el timeout de isVisible)
 * y el spec fallaba sin llegar a escribir la clave.
 *
 * Se empieza SIEMPRE desde la vista del examen: reutilizar el diálogo de un
 * intento fallido hereda el formulario con el error.
 *
 * @returns true si el intento arrancó, false si Moodle rechazó la contraseña
 */
export async function startAttemptWithPassword(
  page: Page,
  quizUrl: string,
  password: string,
  timeoutMs = 15_000,
): Promise<boolean> {
  await page.goto(quizUrl);
  await page.waitForLoadState('domcontentloaded');

  const start = page.getByRole('button', {
    name: /intento|attempt|empezar|start|continuar|continue/i,
  });
  if (await start.first().waitFor({ state: 'visible', timeout: 8_000 }).then(() => true).catch(() => false)) {
    await start.first().click();
  }

  const dialog = page.locator('.modal.show, [role="dialog"], .moodle-dialogue-base[aria-hidden="false"]').first();
  const hasDialog = await dialog
    .waitFor({ state: 'visible', timeout: 8_000 })
    .then(() => true)
    .catch(() => false);
  const root = hasDialog ? dialog : page.locator('#region-main, body').first();

  const unlock = root.getByRole('link', {
    name: /insertar texto|editar contraseña|click to enter|edit password|unmask/i,
  });
  if (await unlock.first().waitFor({ state: 'visible', timeout: 4_000 }).then(() => true).catch(() => false)) {
    await unlock.first().click();
  }

  const field = root.locator('input[name="quizpassword"]').first();
  const attached = await field
    .waitFor({ state: 'attached', timeout: 8_000 })
    .then(() => true)
    .catch(() => false);
  if (!attached) {
    return page.url().includes('/mod/quiz/attempt.php');
  }

  await field.fill(password, { force: true });

  const submit = root.getByRole('button', { name: /comenzar intento|start attempt|reintentar|retry/i });
  if (await submit.first().waitFor({ state: 'visible', timeout: 5_000 }).then(() => true).catch(() => false)) {
    await submit.first().click();
  } else {
    const primary = root.locator('button.btn-primary, input.btn-primary').last();
    if (!(await primary.waitFor({ state: 'visible', timeout: 5_000 }).then(() => true).catch(() => false))) {
      return page.url().includes('/mod/quiz/attempt.php');
    }
    await primary.click();
  }

  return await page
    .waitForURL(/\/mod\/quiz\/attempt\.php/, { timeout: timeoutMs })
    .then(() => true)
    .catch(() => false);
}

export async function answerTrueFalse(page: Page, value: 'True' | 'False' | 'Verdadero' | 'Falso'): Promise<void> {
  // Prefer label click; fall back to radio near text.
  const label = page.getByText(new RegExp(`^\\s*${value}\\s*$`, 'i')).first();
  if (await label.isVisible({ timeout: 3000 }).catch(() => false)) {
    await label.click();
    return;
  }
  const radio = page.locator('.que.truefalse input[type="radio"]').first();
  await radio.check({ force: true });
}

type TinyMceWindow = {
  tinymce?: TinyMceApi;
  tinyMCE?: TinyMceApi;
};

type TinyMceApi = {
  get?: (id: string) => { setContent: (html: string) => void } | null;
  activeEditor?: { setContent: (html: string) => void } | null;
  editors?: Array<{ setContent: (html: string) => void; getElement?: () => Element | null }>;
  triggerSave?: () => void;
};

export async function answerEssay(page: Page, text: string): Promise<void> {
  const essay = page.locator('.que.essay').first();
  await essay.waitFor({ state: 'visible', timeout: 20_000 });
  await essay
    .locator('.tox-edit-area iframe, iframe[id$="_ifr"], textarea')
    .first()
    .waitFor({ state: 'attached', timeout: 20_000 });

  // TinyMCE (editor por defecto en Moodle 5) deja el <textarea> oculto y lo
  // reemplaza con un iframe. Rellenar ese textarea espera "visible y editable"
  // hasta el timeout del test (minutos) mientras el nodo se desprende del DOM.
  //
  // En el segundo intento la página acaba de montarse: el iframe ya está en el
  // DOM pero tinymce.get(id) todavía devuelve null. Escribir en el iframe en
  // ese momento se pierde cuando TinyMCE termina de inicializar desde el
  // textarea vacío, y Gemini rechaza la respuesta vacía.
  const editorReady = await page
    .waitForFunction(() => {
      const root = document.querySelector('.que.essay');
      if (!root) {
        return false;
      }
      const w = window as unknown as TinyMceWindow;
      const tiny = w.tinymce ?? w.tinyMCE;
      if (!tiny) {
        return false;
      }
      const textarea = root.querySelector('textarea');
      const editor =
        (textarea?.id ? tiny.get?.(textarea.id) : null) ??
        tiny.editors?.find((item) => {
          const el = item.getElement?.();
          return !!el && root.contains(el);
        }) ??
        tiny.activeEditor ??
        null;
      return !!editor?.setContent;
    }, null, { timeout: 20_000 })
    .then(() => true)
    .catch(() => false);

  const writeViaApi = async (): Promise<boolean> =>
    page.evaluate((value) => {
      const root = document.querySelector('.que.essay');
      if (!root) {
        return false;
      }
      const w = window as unknown as TinyMceWindow;
      const tiny = w.tinymce ?? w.tinyMCE;
      if (!tiny) {
        return false;
      }
      const textarea = root.querySelector('textarea');
      const editor =
        (textarea?.id ? tiny.get?.(textarea.id) : null) ??
        tiny.editors?.find((item) => {
          const el = item.getElement?.();
          return !!el && root.contains(el);
        }) ??
        tiny.activeEditor ??
        null;
      if (!editor?.setContent) {
        return false;
      }
      editor.setContent(value);
      if (typeof tiny.triggerSave === 'function') {
        tiny.triggerSave();
      }
      return true;
    }, text);

  if (editorReady && (await writeViaApi())) {
    const saved = await page
      .waitForFunction(
        (minLength) => {
          const root = document.querySelector('.que.essay');
          const textarea = root?.querySelector('textarea');
          const raw = (textarea?.value ?? '').replace(/<[^>]+>/g, '').replace(/&nbsp;/gi, ' ').trim();
          return raw.length >= minLength;
        },
        Math.min(8, text.trim().length),
        { timeout: 5_000 },
      )
      .then(() => true)
      .catch(() => false);
    if (saved) {
      return;
    }
  }

  const body = essay.frameLocator('.tox-edit-area iframe, iframe[id$="_ifr"]').first().locator('body');
  if (await body.waitFor({ state: 'visible', timeout: 8_000 }).then(() => true).catch(() => false)) {
    await body.click();
    await body.fill(text);
    await writeViaApi().catch(() => false);
    await page.evaluate(() => {
      const w = window as unknown as TinyMceWindow;
      const tiny = w.tinymce ?? w.tinyMCE;
      tiny?.triggerSave?.();
    });
    await page
      .waitForFunction(
        (minLength) => {
          const root = document.querySelector('.que.essay');
          const textarea = root?.querySelector('textarea');
          const raw = (textarea?.value ?? '').replace(/<[^>]+>/g, '').replace(/&nbsp;/gi, ' ').trim();
          return raw.length >= minLength;
        },
        Math.min(8, text.trim().length),
        { timeout: 8_000 },
      )
      .catch(() => undefined);
    return;
  }

  const area = essay.locator('textarea').first();
  await area.waitFor({ state: 'attached', timeout: 8_000 });
  await area.fill(text, { force: true });
}

/**
 * Marca la opción cuyo texto coincide, en una pregunta de opción múltiple.
 *
 * Se localiza por la etiqueta y no por el índice del radio: el examen puede
 * barajar las respuestas y un índice fijo elegiría la equivocada sin avisar.
 */
export async function answerMultichoice(page: Page, optionText: string): Promise<void> {
  const label = page
    .locator('.que.multichoice label')
    .filter({ hasText: new RegExp(escapeRegExp(optionText), 'i') })
    .first();
  if (await label.isVisible({ timeout: 5000 }).catch(() => false)) {
    await label.click();
    return;
  }

  // Respaldo: buscar el input cuyo texto adyacente coincide.
  const option = page
    .locator('.que.multichoice .answer > div')
    .filter({ hasText: new RegExp(escapeRegExp(optionText), 'i') })
    .first();
  await option.locator('input[type="radio"]').check({ force: true });
}

export async function answerShortanswer(page: Page, text: string): Promise<void> {
  await page.locator('.que.shortanswer input[type="text"]').first().fill(text);
}

export async function answerNumerical(page: Page, value: string): Promise<void> {
  const field = page.locator('.que.numerical input[type="text"], .que.numerical input[type="number"]').first();
  await field.waitFor({ state: 'visible', timeout: 10_000 });
  await field.fill(value);
  await field.blur();
}

/**
 * Resuelve un emparejamiento eligiendo, para cada fila, la respuesta correcta.
 *
 * Cada fila es un <select>. Se emparejan por el TEXTO del enunciado de la fila
 * y no por su posición, porque Moodle puede barajar las filas.
 */
export async function answerMatch(
  page: Page,
  pairs: Array<{ text: string; answer: string }>,
): Promise<void> {
  const rows = page.locator('.que.match tr');
  const count = await rows.count();

  for (let i = 0; i < count; i++) {
    const row = rows.nth(i);
    const select = row.locator('select');
    if ((await select.count()) === 0) {
      continue;
    }
    const rowText = ((await row.textContent()) ?? '').trim();
    const pair = pairs.find((p) => rowText.includes(p.text));
    if (!pair) {
      continue;
    }
    await select.first().selectOption({ label: pair.answer });
  }
}

/**
 * Tipo de la pregunta que se está viendo, leído de las clases de Moodle.
 *
 * `<div class="que multichoice deferredfeedback ...">`. Sirve para responder un
 * examen cuya última ranura es ALEATORIA: el spec no sabe de antemano qué
 * pregunta le va a tocar, así que mira lo que hay y contesta en consecuencia.
 */
export async function currentQuestionType(page: Page): Promise<string | null> {
  const que = page.locator('.que').first();
  if (!(await que.waitFor({ state: 'visible', timeout: 10_000 }).then(() => true).catch(() => false))) {
    return null;
  }
  const cls = (await que.getAttribute('class')) ?? '';
  const known = ['multichoice', 'truefalse', 'shortanswer', 'numerical', 'match', 'essay'];
  return known.find((k) => cls.split(/\s+/).includes(k)) ?? null;
}

/**
 * Contesta la pregunta visible, sea del tipo que sea.
 *
 * @returns el tipo que encontró, o null si la página no tiene preguntas
 */
export async function answerCurrentQuestion(
  page: Page,
  answers: {
    multichoice: string;
    shortanswer: string;
    numerical: string;
    match: Array<{ text: string; answer: string }>;
    truefalse: string;
    essay?: string;
  },
): Promise<string | null> {
  const type = await currentQuestionType(page);
  switch (type) {
    case 'multichoice':
      await answerMultichoice(page, answers.multichoice);
      break;
    case 'shortanswer':
      await answerShortanswer(page, answers.shortanswer);
      break;
    case 'numerical':
      await answerNumerical(page, answers.numerical);
      break;
    case 'match':
      await answerMatch(page, answers.match);
      break;
    case 'truefalse':
      await answerTrueFalse(page, answers.truefalse as 'Verdadero');
      break;
    case 'essay':
      await answerEssay(page, answers.essay ?? 'Respuesta de la suite automatizada.');
      break;
    default:
      return null;
  }
  return type;
}

/**
 * Marca la pregunta visible "para revisar" (flujo 6).
 *
 * En pantalla la bandera es un icono que cambia de color por JavaScript, y el
 * guardado va por AJAX (core_question_update_flag). Por eso esta función no se
 * conforma con hacer clic: espera a que el botón de navegación correspondiente
 * se marque, que es la señal de que el servidor ya lo sabe. La prueba
 * definitiva la da inspect.php leyendo question_attempts.flagged.
 *
 * @returns true si la bandera quedó puesta
 */
export async function flagCurrentQuestion(page: Page): Promise<boolean> {
  const button = page.locator('.que .questionflag button, .que .questionflag a').first()
    .or(page.getByRole('button', { name: /marcar pregunta|flag question/i }));
  if (await button.waitFor({ state: 'visible', timeout: 5_000 }).then(() => true).catch(() => false)) {
    await button.click();
  } else {
    const checkbox = page.locator('input.questionflagcheckbox').first();
    if ((await checkbox.count()) === 0) {
      return false;
    }
    const label = page.locator('.questionflag label, .questionflag a, .questionflag button').first();
    if (await label.waitFor({ state: 'visible', timeout: 2_000 }).then(() => true).catch(() => false)) {
      await label.click();
    } else {
      await checkbox.check({ force: true }).catch(() => undefined);
    }
  }

  // El guardado va por AJAX. En Moodle 5 la señal fiable es el botón de
  // navegación con clase flagged: el checkbox suele estar oculto.
  const flaggedNav = page.locator('#mod_quiz_navblock a.qnbutton.flagged');
  if (await flaggedNav.first().waitFor({ state: 'attached', timeout: 8_000 }).then(() => true).catch(() => false)) {
    return true;
  }
  return page.locator('input.questionflagcheckbox').first().isChecked().catch(() => false);
}

/**
 * Salta a la ranura N usando el navegador lateral del intento.
 *
 * Navegar así —y no con "Página siguiente"— es lo que ejercita de verdad el
 * flujo 6: el alumno puede ir a cualquier pregunta y volver, y las respuestas
 * ya escritas tienen que seguir ahí.
 *
 * Los botones se eligen por POSICIÓN, no por texto. Cada botón del navegador
 * contiene, además del número, texto oculto para lectores de pantalla
 * ("Pregunta 2 · Esta página"), así que filtrar por `hasText: /^2$/` no
 * encontraba nada y la navegación fallaba con un mensaje que apuntaba al sitio
 * equivocado.
 */
export async function goToQuestionSlot(page: Page, slot: number): Promise<boolean> {
  const buttons = page.locator('#mod_quiz_navblock a.qnbutton');

  // Moodle 5 (Boost) deja el bloque de navegación en un cajón cerrado.
  // Sin abrirlo, los qnbutton existen en el DOM pero no son visibles y
  // click() se queda reintentando hasta el timeout del test.
  if ((await buttons.count()) === 0 || !(await buttons.nth(Math.max(0, slot - 1)).isVisible().catch(() => false))) {
    const openDrawer = page.getByRole('button', {
      name: /abrir cajón|open block drawer|bloques/i,
    });
    if (await openDrawer.first().waitFor({ state: 'visible', timeout: 3_000 }).then(() => true).catch(() => false)) {
      await openDrawer.first().click();
      await buttons.first().waitFor({ state: 'visible', timeout: 8_000 }).catch(() => undefined);
    }
  }

  if ((await buttons.count()) < slot) {
    return false;
  }

  const target = buttons.nth(slot - 1);
  await target.click({ force: true });

  // Moodle no navega con el href: el click intercepta, rellena #followingpage
  // y envía #responseform. waitForLoadState('domcontentloaded') ya está
  // cumplido ANTES de ese POST, así que el spec seguía en la pregunta anterior
  // y se saltaba la numérica (3/4 en vez de 4/4).
  const landed = await page
    .waitForFunction(
      (index) => {
        const list = document.querySelectorAll('#mod_quiz_navblock a.qnbutton');
        const btn = list.item(index);
        return !!btn && /\bthispage\b/.test(btn.className);
      },
      slot - 1,
      { timeout: 15_000 },
    )
    .then(() => true)
    .catch(() => false);
  if (!landed) {
    return false;
  }
  await page.locator('.que').first().waitFor({ state: 'visible', timeout: 10_000 }).catch(() => undefined);
  return true;
}

export async function goToNextPage(page: Page): Promise<void> {
  const next = page.getByRole('button', { name: /siguiente|next/i });
  if (await next.isVisible({ timeout: 2000 }).catch(() => false)) {
    await next.click();
    await page.waitForLoadState('domcontentloaded');
  }
}

/**
 * Entrega el intento y deja la página en la REVISIÓN, devolviendo su URL.
 *
 * El detalle que importa: la ruta pasa por `summary.php` (el resumen previo) y
 * termina en `review.php`. Esperar `/(review|summary|view)\.php/` —como se hacía
 * antes— se cumplía ya en el resumen, así que la espera terminaba una pantalla
 * ANTES de tiempo y `page.url()` devolvía la del resumen.
 *
 * Eso hacía que todo lo que viniera después mirase la página equivocada: el
 * aviso de penalización no aparecía (en el resumen no se pinta, y con razón),
 * y la comprobación de "sin descuento" del alumno modelo daba verde porque ahí
 * tampoco hay ningún aviso. Dos falsos veredictos con la misma raíz.
 *
 * @returns URL de la revisión del intento recién entregado
 */
export async function submitAttempt(page: Page): Promise<string> {
  // "Finish attempt" / "Terminar intento" → summary page.
  const finish = page.getByRole('button', { name: /terminar|finish attempt|enviar todo|submit all/i });
  if (await finish.first().isVisible({ timeout: 8000 }).catch(() => false)) {
    await finish.first().click();
  }

  // Summary: "Submit all and finish".
  const submit = page.getByRole('button', {
    name: /enviar todo y terminar|submit all and finish/i,
  });
  await submit.first().click({ timeout: 20_000 });

  // Confirmation modal (Bootstrap / Moodle dialogue).
  const modal = page.locator('.modal.show[data-region="modal-container"], .moodle-dialogue-base[aria-hidden="false"], [role="dialog"].modal.show');
  await modal.first().waitFor({ state: 'visible', timeout: 10_000 });
  const confirm = modal.first().getByRole('button', {
    name: /enviar todo y terminar|submit all and finish|sí|yes|confirmar|confirm|aceptar|ok/i,
  });
  await confirm.last().click({ timeout: 15_000 });

  // A propósito SIN 'summary': el resumen es la pantalla de la que venimos, y
  // aceptarla aquí es lo que dejaba la espera corta.
  await page.waitForURL(/\/mod\/quiz\/(review|view)\.php/, { timeout: 90_000 });

  // Si las opciones de revisión no permitieran ver el intento al terminar,
  // Moodle deja al alumno en la página del examen. Desde ahí se entra por el
  // enlace de revisión del último intento.
  if (!page.url().includes('/review.php')) {
    const reviewLink = page.locator('a[href*="review.php?attempt="]').last();
    await reviewLink.waitFor({ state: 'visible', timeout: 20_000 });
    await reviewLink.click();
    await page.waitForURL(/\/mod\/quiz\/review\.php/, { timeout: 30_000 });
  }

  await page.waitForLoadState('domcontentloaded');
  return page.url();
}

/** Extrae el id de intento de una URL de revisión o de intento. */
export function attemptIdFromUrl(url: string): number | null {
  const match = url.match(/attempt=(\d+)/);
  return match ? Number(match[1]) : null;
}

/**
 * ¿La revisión está mostrando el bloque de "Respuesta correcta"?
 *
 * Es la mitad negativa del flujo 4: con la casilla apagada, este bloque NO
 * puede existir. Comprobar sólo que la nota se ve dejaría pasar un examen con
 * todas las opciones abiertas.
 */
export async function hasRightAnswerBlock(page: Page): Promise<boolean> {
  return (await page.locator('.que .rightanswer').count()) > 0;
}

/** ¿La revisión está mostrando la puntuación de cada pregunta? */
export async function hasQuestionMarks(page: Page): Promise<boolean> {
  return (await page.locator('.que .grade').count()) > 0;
}

/**
 * Simulates >N tab focus losses using visibilitychange (debounce = 1s).
 */
export async function simulateFocusLosses(page: Page, times: number): Promise<void> {
  const badge = page.locator('#local-quiz-tools-focus-badge');
  await badge.waitFor({ state: 'visible', timeout: 15_000 });

  for (let i = 0; i < times; i++) {
    await page.evaluate(() => {
      Object.defineProperty(document, 'hidden', { configurable: true, get: () => true });
      Object.defineProperty(document, 'visibilityState', {
        configurable: true,
        get: () => 'hidden',
      });
      document.dispatchEvent(new Event('visibilitychange'));
    });
    // Esperar a que el servidor confirme ESTE evento. El anti-rebote es 1 s y
    // ajax.php puede tardar más en el primer POST: un timeout fijo se adelanta
    // y el siguiente evento se pierde.
    await page.waitForFunction(
      (count) => {
        const el = document.getElementById('local-quiz-tools-focus-badge');
        const text = el?.textContent ?? '';
        const match = text.match(/(\d+)/);
        return !!match && Number(match[1]) >= count;
      },
      i + 1,
      { timeout: 15_000 },
    );
    await page.evaluate(() => {
      Object.defineProperty(document, 'hidden', { configurable: true, get: () => false });
      Object.defineProperty(document, 'visibilityState', {
        configurable: true,
        get: () => 'visible',
      });
      document.dispatchEvent(new Event('visibilitychange'));
    });
    // Debounce window in focus_tracker.js is 1000ms.
    await page.waitForTimeout(1100);
  }
}

/** Contenedor del aviso vivo de prórroga (quizaccess_gracepenalty). */
export const GRACE_NOTICE = '#quizaccess-gracepenalty-live';

/**
 * Espera hasta estar CLARAMENTE dentro de la prórroga penalizada.
 *
 * Aquí estaba el fallo que dejaba pasar un test en verde sin probar nada: se
 * esperaba `límite + 2s`, pero quizaccess_gracepenalty tiene un margen de
 * cortesía (`tolerance`, 5 s por defecto) por debajo del cual NO penaliza a
 * propósito. La entrega caía dentro de ese margen, el plugin hacía justo lo que
 * debía —no descontar— y el spec lo daba por bueno porque no comprobaba la
 * penalización. De ahí el intento de 48 s sin descuento.
 *
 * Ahora se sobrepasa la tolerancia con margen, sin acercarse al final de la
 * prórroga (ahí el core auto-envía y el intento se cerraría solo, a mitad de
 * las aserciones).
 *
 * @param timeLimitSeconds límite nominal del examen
 * @param toleranceSeconds margen de cortesía del plugin
 * @param graceSeconds duración total de la prórroga
 * @param startedAt Date.now() del arranque del intento
 */
export async function waitPastNominalLimit(
  page: Page,
  opts: {
    timeLimitSeconds: number;
    toleranceSeconds: number;
    graceSeconds: number;
    startedAt: number;
  },
): Promise<void> {
  const { timeLimitSeconds, toleranceSeconds, graceSeconds, startedAt } = opts;

  // Cuánto pasarse del límite: por encima de la tolerancia con holgura, pero
  // dejando la segunda mitad de la prórroga libre para enviar sin carreras.
  const overshoot = Math.min(toleranceSeconds + 5, Math.max(1, graceSeconds / 2));
  const target = timeLimitSeconds + overshoot;

  const elapsed = (Date.now() - startedAt) / 1000;
  const remaining = target - elapsed;
  if (remaining > 0) {
    await page.waitForTimeout(remaining * 1000);
  }
}

/**
 * Estado del aviso vivo, tal y como lo escribe el módulo AMD.
 *
 * 'normal' antes del vencimiento nominal, 'grace' dentro de la prórroga,
 * 'submitting' cuando se agotó y el core está enviando.
 */
export async function getGraceNoticeState(page: Page): Promise<string | null> {
  return page.locator(GRACE_NOTICE).first().getAttribute('data-gracepenalty-state');
}

/**
 * Espera a que el aviso vivo cambie de fase SIN recargar la página.
 *
 * Es la comprobación de que el aviso es realmente vivo: si dependiera del
 * render del servidor, un alumno quieto en la misma pregunta nunca lo vería
 * cambiar y esto se quedaría en 'normal' hasta agotar el timeout.
 */
export async function waitForGraceState(
  page: Page,
  state: 'normal' | 'grace' | 'submitting',
  timeoutMs = 90_000,
): Promise<void> {
  await page
    .locator(`${GRACE_NOTICE}[data-gracepenalty-state="${state}"]`)
    .first()
    .waitFor({ state: 'attached', timeout: timeoutMs });
}

/**
 * ¿El temporizador del core quedó marcado como "en prórroga"?
 *
 * Es la segunda mitad del aviso: el mensaje se puede pasar por alto, el
 * cronómetro en rojo no.
 */
export async function isTimerFlaggedAsGrace(page: Page): Promise<boolean> {
  const timer = page.locator('#quiz-timer');
  if ((await timer.count()) === 0) {
    return false;
  }
  const cls = (await timer.first().getAttribute('class')) ?? '';
  return cls.includes('gracepenalty-timer-grace');
}

/**
 * Estado del aviso en la página de revisión.
 *
 *   'applied' → el descuento ya está en la nota.
 *   'pending' → el intento llegó tarde pero el examen espera corrección manual
 *               (con una pregunta de ensayo, al entregar todavía no hay nota),
 *               así que el descuento se anuncia y se aplicará al corregir.
 *   null      → no hay aviso: la entrega fue puntual.
 */
export async function readReviewPenaltyState(
  page: Page,
  opts: { expectNotice?: boolean } = {},
): Promise<'applied' | 'pending' | null> {
  const read = async () => {
    const notice = page.locator('.quizaccess-gracepenalty-notice').first();
    if ((await notice.count()) === 0) {
      return null;
    }
    const state = await notice.getAttribute('data-gracepenalty-state');
    return state === 'applied' || state === 'pending' ? state : null;
  };

  const state = await read();
  if (state || !opts.expectNotice) {
    return state;
  }

  // El plugin reconcilia de forma perezosa al renderizar la revisión: la fila
  // de bitácora de un intento recién enviado puede escribirse durante ese mismo
  // render. Una recarga garantiza leer el estado ya asentado. Solo se hace
  // cuando se espera que haya aviso, para no encubrir el caso "no hay ninguno".
  await page.reload({ waitUntil: 'domcontentloaded' });
  return read();
}

/**
 * Lee el desglose de la penalización en la página de revisión.
 *
 * El aviso trae "Nota antes de la penalización: X … Penalización aplicada: P%
 * … Nota final: Y". Se devuelven los tres números para poder afirmar que
 * Y = X · (1 − P/100), que es lo único que demuestra que el descuento se
 * aplicó de verdad y no solo que hay un cartel bonito.
 *
 * Devuelve null mientras el descuento esté pendiente de corrección manual:
 * ahí todavía no hay cifras, solo el anuncio.
 */
export async function readPenaltyBreakdown(
  page: Page,
): Promise<{ percent: number; raw: number; final: number } | null> {
  const notice = page.locator('.quizaccess-gracepenalty-notice').first();
  if ((await notice.count()) === 0) {
    return null;
  }

  // Las tres cifras van marcadas con <strong> en la cadena de idioma, en este
  // orden: nota bruta, porcentaje, nota final. Anclarse a eso es estable en
  // español y en inglés; contar números sueltos del texto no lo sería (el
  // mensaje también lleva los segundos de retraso y la nota máxima).
  const strongs = notice.locator('strong');
  const count = await strongs.count();
  if (count < 3) {
    return null;
  }

  // Locale es-ES: los decimales vienen con coma.
  const toNumber = (raw: string) => Number(raw.replace(/[^\d,.-]/g, '').replace(',', '.'));
  const values = await strongs.allTextContents();

  return {
    raw: toNumber(values[0]),
    percent: toNumber(values[1]),
    final: toNumber(values[2]),
  };
}

function escapeRegExp(text: string): string {
  return text.replace(/[.*+?^${}()|[\]\\]/g, '\\$&');
}
