# webhook-receiver/

Microservicio Node.js + Express que recibe el POST del **Cambio 3**
(notificación de resultado al enviar un intento de examen).

Corre como un servicio más del `docker-compose.yml`, así que Moodle lo alcanza
por nombre de red: **`http://webhook-receiver:3000/webhook`**. Esa es la URL que
va en el ajuste *Webhook URL* del plugin, **no** `localhost`: para el contenedor
de Moodle, `localhost` es él mismo.

Desde tu máquina se publica en `http://localhost:3000`.

## Endpoints

| Método | Ruta | Respuesta | Para qué |
|---|---|---|---|
| `POST` | `/webhook` | `200 OK` | Endpoint real. Imprime el payload en consola. |
| `POST` | `/webhook/fail` | `503` | Fuerza el camino de **reintento** de la adhoc task sin apagar nada. |
| `GET` | `/deliveries` | `200 OK` | Últimos payloads recibidos (memoria, máx. 100). |
| `GET` | `/health` | `200 OK` | Healthcheck de docker-compose. |

## Contrato de códigos HTTP

Lo que devuelve este servicio determina qué hace Moodle:

- **2xx** → la tarea se marca como `success` en `local_quiz_tools_wh_logs` y termina.
- **5xx / 408 / 429 / timeout / conexión rechazada** → fallo **transitorio**: la
  adhoc task lanza `moodle_exception` y el cron la reintenta con backoff
  exponencial (1m, 2m, 4m… hasta 24h).
- **4xx** → fallo **permanente**: se registra en la bitácora y **no** se
  reintenta. Reenviar un payload que el receptor rechaza por su contenido, o una
  URL que no existe, solo quemaría cron.

## Ejecución

Con el stack:

```bash
docker compose up -d webhook-receiver
docker compose logs -f webhook-receiver
```

Suelto, sin Docker:

```bash
cd webhook-receiver
npm install
npm start          # http://localhost:3000
```

## Prueba rápida sin Moodle

```bash
curl -X POST http://localhost:3000/webhook \
  -H "Content-Type: application/json" \
  -d '{"student":{"fullname":"Ana Pérez"},"quiz":{"name":"Examen 1"},"attempt":{"id":1,"grade":8.5},"finalgrade":8.5}'
```

## Variables de entorno

| Variable | Default | Descripción |
|---|---|---|
| `PORT` | `3000` | Puerto de escucha. |
| `HOST` | `0.0.0.0` | Interfaz. Debe ser `0.0.0.0` dentro de Docker. |
| `MAX_HISTORY` | `100` | Cuántas entregas guarda `/deliveries` en memoria. |

> El historial es **en memoria** a propósito: la fuente de verdad de la
> auditoría es la tabla `local_quiz_tools_wh_logs` del lado de Moodle. Este
> servicio es el receptor de validación, no el sistema de registro.
