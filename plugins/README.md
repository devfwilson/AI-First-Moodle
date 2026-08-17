# plugins/

Codigo fuente de los plugins propios. Se monta en el contenedor de Moodle en
`/plugins` (fuera del dirroot) y se enlaza al dirroot con
`docker/moodle/init/10-link-plugins.sh`.

| Carpeta local | Ruta dentro de Moodle | Componente | Cubre |
|---|---|---|---|
| `local/quiz_tools/` | `local/quiz_tools/` | `local_quiz_tools` | Cambios 1, 2 y 3 |
| `quiz/accessrule/gracepenalty/` | `mod/quiz/accessrule/gracepenalty/` | `quizaccess_gracepenalty` | Cambio 4 |

Los dos estan implementados. Cada uno tiene su propio README con la
configuracion y las decisiones tecnicas.

## Por que dos plugins y no uno

- **Cambios 1, 2 y 3** son endpoints AJAX, una tabla propia, un event observer y
  una adhoc task. Un plugin `local` es la capa correcta: puede definir tablas,
  tareas, servicios web y observers.
- **Cambio 4** necesita ademas inyectar campos en el formulario de ajustes del
  cuestionario (`add_settings_form_fields`). Eso solo lo permite un subplugin
  `quizaccess_*`, y Moodle obliga a que viva en `mod/quiz/accessrule/`. De ahi la
  segunda montura.

En ningun caso se toca el core.

## Ojo con el symlink

`10-link-plugins.sh` **no enlaza** una carpeta que no tenga `version.php`, y solo
corre al arrancar el contenedor. Si se anade un plugin nuevo con el stack ya
levantado, hay que reiniciar el contenedor (o hacer `down -v` y volver a
levantar) para que el enlace exista.
