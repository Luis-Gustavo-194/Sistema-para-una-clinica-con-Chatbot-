# Sistema de citas para una clínica con chatbot

Aplicación web para gestionar las citas médicas de una clínica, con tres tipos de usuario (paciente, médico y administrador) y un **asistente virtual** que entiende mensajes en español y permite agendar, cancelar o reprogramar citas conversando.

El proyecto tiene dos partes que se ejecutan a la vez:

| Carpeta | Qué es | Tecnología | Puerto |
|---|---|---|---|
| [`sistema_citas/`](sistema_citas) | Aplicación web (pantallas, lógica de citas, base de datos) | Laravel 13 (PHP 8.3), Tailwind CSS, Alpine.js, MySQL | `8000` |
| [`Clinica/`](Clinica) | Motor de lenguaje natural (NLP) del chatbot | Python, FastAPI, BETO (PyTorch + Transformers), spaCy | `8001` |

```
Navegador ──► Laravel (localhost:8000) ──► MySQL (sistema_citas_medicas)
                    │                          ▲
                    └──► API del chatbot (127.0.0.1:8001/nlp/parse)
                         intención (BETO) + entidades (spaCy EntityRuler con el catálogo de la BD)
```

Laravel recibe cada mensaje del chat y se lo envía a la API de Python. La API responde con la **intención** detectada por un modelo **BETO afinado** (por ejemplo `agendar_cita`, con su probabilidad) y con las **entidades** del mensaje (especialidad, médico, fecha, hora y DNI). Con eso, Laravel guía la conversación (especialidad → médico → horario → DNI → resumen) y guarda la cita en la base de datos. Si la API de Python no responde, el chat sigue funcionando con un menú de opciones y un extractor de entidades de respaldo en Laravel.

---

## Requisitos

- [PHP 8.3 o superior](https://www.php.net/downloads) y [Composer](https://getcomposer.org/)
- [Node.js 20 o superior](https://nodejs.org/) (incluye npm)
- [MySQL 8 o superior](https://dev.mysql.com/downloads/) (por ejemplo con MySQL Workbench). Si usas XAMPP/MariaDB, lee la nota del paso 2.
- [Python 3.12](https://www.python.org/downloads/)
- [Git](https://git-scm.com/)

## Instalación

### 1. Clonar el repositorio

```bash
git clone https://github.com/Luis-Gustavo-194/Sistema-para-una-clinica-con-Chatbot-.git
cd Sistema-para-una-clinica-con-Chatbot-
```

### 2. Crear la base de datos

El archivo [`sistema_citas/Dump20261026.sql`](sistema_citas/Dump20261026.sql) crea la base de datos `sistema_citas_medicas` con todas sus tablas y datos de prueba (especialidades, médicos, horarios, pacientes y citas).

**Opción A — MySQL Workbench:** *Server → Data Import → Import from Self-Contained File*, elige `Dump20261026.sql` y pulsa *Start Import*.

**Opción B — consola:**

```bash
mysql -u root -p < sistema_citas/Dump20261026.sql
```

> **XAMPP / MariaDB:** MariaDB no reconoce la collation `utf8mb4_0900_ai_ci` de MySQL 8. Antes de importar, abre el `.sql` en un editor y reemplaza todas las apariciones de `utf8mb4_0900_ai_ci` por `utf8mb4_unicode_ci`. Luego impórtalo desde phpMyAdmin (*Importar*).

> El dump trae la estructura base. Los cambios posteriores (bloqueo de cuentas, rol Recepcionista, seguro y consentimiento del paciente, índices de búsqueda, canal de la bitácora y la tabla de recuperación de contraseñas) se aplican con `php artisan migrate` en el paso 3. Las migraciones solo agregan columnas, índices y tablas: no borran datos.

### 3. Configurar y levantar Laravel

```bash
cd sistema_citas
composer install
npm install
cp .env.example .env          # en Windows (cmd): copy .env.example .env
php artisan key:generate
```

Abre `.env` y revisa los datos de conexión a MySQL (normalmente solo hace falta poner tu contraseña):

```env
DB_CONNECTION=mysql
DB_HOST=127.0.0.1
DB_PORT=3306
DB_DATABASE=sistema_citas_medicas
DB_USERNAME=root
DB_PASSWORD=tu_contraseña
```

Aplica las migraciones sobre la base importada y crea la cuenta de prueba de Recepcionista (el seeder es idempotente: no duplica lo que ya existe):

```bash
php artisan migrate
php artisan db:seed --class=DatosPruebaSeeder
```

Para que el sistema envíe los correos de recuperación de contraseña por Gmail, crea una [contraseña de aplicación](https://myaccount.google.com/apppasswords) en tu cuenta de Google (requiere la verificación en 2 pasos) y complétala en `.env`:

```env
MAIL_MAILER=smtp
MAIL_HOST=smtp.gmail.com
MAIL_PORT=587
MAIL_USERNAME=tu_correo@gmail.com
MAIL_PASSWORD="xxxx xxxx xxxx xxxx"
MAIL_FROM_ADDRESS="tu_correo@gmail.com"
```

Mientras no lo configures, deja `MAIL_MAILER=log`: los correos (con su enlace) se escriben en `storage/logs/laravel.log`. El bloqueo por intentos fallidos se ajusta con `LOGIN_MAX_INTENTOS` (5) y `LOGIN_MINUTOS_BLOQUEO` (15).

Compila los estilos y scripts, y arranca el servidor:

```bash
npm run build
php artisan serve
```

La web queda en **http://localhost:8000**. (Si vas a modificar estilos o JavaScript, usa `npm run dev` en otra terminal en lugar de `npm run build`.)

### 4. Instalar y levantar el chatbot

En **otra terminal**, desde la raíz del repositorio:

```bash
cd Clinica
python -m venv venv
venv\Scripts\activate          # Windows
# source venv/bin/activate     # macOS / Linux
pip install -r requirements-dev.txt   # producción: requirements.txt
copy .env.example .env               # macOS / Linux: cp .env.example .env
python entrenamiento_beto.py         # la primera vez: afina BETO (~2 min en CPU) y crea modelo_beto/
uvicorn api_chatbot:app --port 8001
```

En `Clinica/.env` pon los datos de tu MySQL (`DB_*`, los mismos de Laravel): la API lee de ahí las especialidades y los médicos activos para reconocerlos en los mensajes. El modelo afinado (`modelo_beto/`, ~420 MB) no se guarda en Git: entrénalo con `python entrenamiento_beto.py` o descárgalo de Hugging Face poniendo `BETO_MODELO=<usuario>/<repositorio>` y `HF_TOKEN` en `.env`.

Cuando veas `¡Modelo cargado!`, la API está lista. Puedes probarla sola en **http://127.0.0.1:8001/docs** (endpoint `POST /nlp/parse` con `{"texto": "quiero una cita de cardiología mañana a las 10"}`) y comprobarla desde Laravel con `php artisan chatbot:salud`.

Con las dos terminales abiertas (Laravel en 8000 y el chatbot en 8001) el sistema está completo.

---

## Cuentas de prueba

Todas las cuentas del dump usan la contraseña **`Prueba123*`**. Algunas para empezar:

| Rol | Correo |
|---|---|
| Administrador | `admin@clinica.com` |
| Recepcionista | `recepcion@clinica.com` (la crea `DatosPruebaSeeder`) |
| Médico | `carlos.perez@clinica.com` |
| Médico | `ana.torres@clinica.com` |
| Paciente | `mario.quispe@pacientes.clinica.com` (DNI `70000001`) |
| Paciente | `ana.gonzales@pacientes.clinica.com` (DNI `45871236`) |

También puedes crear un paciente nuevo desde **Registrarse** en la página de inicio.

## Cómo funciona

Entra a http://localhost:8000 e inicia sesión. Cada rol ve su propio panel:

- **Paciente:** ve sus próximas citas (con filtro por estado), agenda una cita nueva eligiendo especialidad, médico y horario disponible, reprograma o cancela citas (hasta 24 h antes), consulta su historia clínica y edita su perfil y contraseña. Si otro paciente toma el horario mientras elige, el formulario recarga los horarios libres y le propone los más cercanos.
- **Médico:** ve su agenda del día y sus citas, cambia el estado de una cita, registra la atención (diagnóstico, indicaciones y receta, que pasan a la historia clínica del paciente) y define sus horarios de atención por día de la semana.
- **Recepcionista:** busca pacientes por DNI o por nombres y apellidos (basta con el inicio, por ejemplo "Gonz"), consulta su ficha con sus últimas citas, y registra o edita pacientes con su seguro y el consentimiento de datos. Al registrar un paciente se le envía un correo para que cree su contraseña. Desde la ficha **reserva citas** para el paciente y las **cancela** (incluso con menos de 24 h).
- **Administrador:** ve un tablero con indicadores (citas, médicos, especialidades) y administra especialidades y médicos (crear, editar, activar o desactivar). Lo que se desactiva deja de ofrecerse en el chatbot. También:
  - en **Usuarios** asigna el rol de cada cuenta (Paciente, Recepcionista o Administrador) y crea cuentas de personal;
  - edita los **horarios** de cualquier médico y los **datos de la clínica** (nombre, teléfonos, dirección, horario de atención);
  - revisa la **Auditoría** con filtros (texto, tabla, canal, fechas), con los intentos de acceso fallidos resaltados;
  - entra al módulo de recepción.

Cualquier visitante puede consultar el **directorio médico** (`/directorio`): los médicos activos por especialidad con sus días y horas de atención.

**Seguridad y bitácora:**

- Tras 5 intentos fallidos de inicio de sesión, la cuenta se bloquea 15 minutos.
- Desde el login, **¿Olvidaste tu contraseña?** envía por correo un enlace de un solo uso que vence en 60 minutos.
- El registro pide aceptar el tratamiento de datos personales (Ley N.° 29733).
- Cada acción queda en la tabla `auditorias` con su canal (`web` o `chatbot`), incluidos los inicios y cierres de sesión y los intentos fallidos. Los DNI, correos y teléfonos se guardan parcialmente ocultos (por ejemplo `76****10`).
- **Reservas a prueba de choques:**
  - web, chatbot y recepción reservan con el mismo servicio (`CitaService`);
  - el servicio bloquea la fila del médico durante la reserva y reintenta si MySQL detecta un interbloqueo;
  - además, un índice único sobre una columna generada impide que dos citas vigentes ocupen el mismo turno;
  - cada cita guarda su canal de origen (`web`, `chatbot` o `recepcion`);
  - al reservar o reprogramar se envía un correo de confirmación, que se desactiva con `CITAS_CORREO_CONFIRMACION=false`.

### Pruebas de concurrencia y de estrés (HU12)

La suite normal (`php artisan test`) usa SQLite en memoria. Hay además dos pruebas contra MySQL real:

- **Concurrencia:** lanza 20 procesos PHP que reservan a la vez. Usa la base aparte `sistema_citas_testing`, que se crea sola; nunca toca tu base.

  ```bash
  php artisan test --testsuite=Concurrencia
  ```

- **Estrés web + chatbot:**
  - crea un médico y pacientes temporales, simula usuarios simultáneos y muestra los tiempos (p50/p95);
  - comprueba que no haya dobles reservas y borra lo que creó;
  - el servidor de PHP de Windows atiende una petición a la vez, así que levanta varios en paralelo desde `public/`;
  - para la parte del chatbot debe estar corriendo `uvicorn`;
  - úsalo contra una **copia** de la base: los servidores y el comando deben apuntar a la misma base (`DB_DATABASE`).

  ```bash
  cd public
  php -S 127.0.0.1:8101 ../vendor/laravel/framework/src/Illuminate/Foundation/resources/server.php   # repetir con 8102, 8103...
  cd ..
  php artisan prueba:estres --usuarios=40 --chat=50 --url=http://127.0.0.1:8101 --url=http://127.0.0.1:8102
  ```

### El chatbot

El asistente aparece como un botón flotante en la página de inicio y en los paneles de paciente y médico. Prueba frases como:

| Escribes… | Intención detectada | Qué hace el bot |
|---|---|---|
| "hola", "buenas tardes" | `saludo` | Se presenta y dice qué puede hacer |
| "quiero sacar una cita médica", "necesito cita" | `agendar_cita` | Pide la especialidad, el médico, el horario y tu DNI (si no iniciaste sesión), muestra un resumen y registra la cita |
| "quiero cancelar mi turno" | `cancelar_cita` | Muestra tus citas vigentes y cancela la que elijas |
| "necesito cambiar la fecha de mi cita" | `reprogramar_cita` | Muestra tus citas vigentes y te ofrece nuevos horarios |
| "qué especialidades tienen" | `consultar_especialidades` | Lista las especialidades activas |
| "muéstrame mi agenda" (como médico) | `consultar_agenda_medico` | Muestra las próximas citas del médico con sesión iniciada |
| "quiero hablar con una persona", "¿cuánto cuesta la consulta?" | `derivar_recepcion` | Da los teléfonos, el horario y la dirección de recepción |
| "gracias, hasta luego" | `despedida` | Se despide |

Si escribes todo de una vez ("cita de cardiología con la Dra. Torres mañana a las 10, mi DNI es 70000001"), el bot se salta las preguntas ya respondidas. Si iniciaste sesión como paciente, no te pide el DNI. En cualquier momento puedes escribir **atrás**, **cambiar médico/horario/especialidad** o **cancelar**.

Si el modelo no está seguro (probabilidad menor a `CHATBOT_UMBRAL_CONFIANZA`, 60 %), pregunta "¿Quisiste decir…?" con las intenciones más probables; por debajo de `CHATBOT_UMBRAL_ACLARACION` (40 %) ofrece el menú.

### Reentrenar y evaluar el modelo

Las frases de cada intención, con sus entidades marcadas, están en [`Clinica/dataset.json`](Clinica/dataset.json). Para añadir frases o intenciones:

1. Edita `dataset.json`.
2. Desde `Clinica/` ejecuta `python entrenamiento_beto.py`. Afina BETO (`dccuchile/bert-base-spanish-wwm-cased`) con el 80 % de las frases y deja el 20 % para la prueba (siempre las mismas, guardadas en `resultados/division.json`; usa `--nueva-division` para sortear otras).
3. Ejecuta `python evaluacion.py --nota "qué cambiaste"`. Compara BETO con el modelo anterior (TF-IDF + LinearSVC) y deja en `resultados/` las métricas (accuracy, precisión, recall, F1, matriz de confusión), las frases nuevas y de control, el análisis del umbral y la latencia.
4. Ejecuta las pruebas: `python -m pytest tests` (incluye la prueba de respuesta en menos de 3 s).
5. Reinicia `uvicorn`. Puedes probar el modelo en consola con `python prueba_bot.py`.

Si agregas una intención nueva, también hay que registrarla en `sistema_citas/config/chatbot.php` y en `EJECUTORES` de `sistema_citas/app/Http/Controllers/ChatbotController.php`.

**Publicar el modelo (Railway):** los pesos se publican en un repositorio privado de Hugging Face. Con un token de escritura: `set HF_TOKEN=hf_xxx` y luego `python subir_modelo.py <usuario>/<repositorio>`. En el servicio de Railway del chatbot define `BETO_MODELO=<usuario>/<repositorio>`, `HF_TOKEN` (de lectura), las variables `DB_*` de la base y `PORT=8001`; usa el comando de inicio `uvicorn api_chatbot:app --host "" --port $PORT` (escucha en IPv4 e IPv6) y el healthcheck `/salud`. El servicio usa unos 840 MB de RAM (plan Hobby) y `torch` para CPU (ya configurado en `requirements.txt`). En el servicio de Laravel, `CHATBOT_UMBRAL_CONFIANZA` y `CHATBOT_UMBRAL_ACLARACION` ahora son probabilidades (0.60 y 0.40): si tenían los valores del modelo anterior (0.0 y -0.5), cámbialos o bórralos. Si tienes GPU NVIDIA y quieres entrenar con ella, instala la versión de `torch` con CUDA desde https://pytorch.org.

---

## Problemas comunes

| Problema | Solución |
|---|---|
| El chat responde *"El motor NLP de Python no responde."* | La API no está corriendo en el puerto 8001. Levántala con `uvicorn api_chatbot:app --port 8001` desde `Clinica/`. |
| `/salud` responde `sin_modelo` (503) | Falta `modelo_beto/`: ejecuta `python entrenamiento_beto.py`, o revisa `BETO_MODELO` y `HF_TOKEN` en `Clinica/.env`. |
| El bot no reconoce especialidades ni médicos | La API no pudo leer MySQL: revisa `DB_*` en `Clinica/.env` (el error aparece en `/salud`, en `catalogo.error`). |
| `Unknown collation: 'utf8mb4_0900_ai_ci'` al importar | Estás usando MariaDB (XAMPP). Reemplaza la collation por `utf8mb4_unicode_ci` como se indica en el paso 2. |
| `Vite manifest not found` | Falta compilar el front: ejecuta `npm run build` en `sistema_citas/`. |
| `SQLSTATE[HY000] [1045] Access denied` | Revisa `DB_USERNAME` y `DB_PASSWORD` en `sistema_citas/.env`. |
| `No application encryption key has been specified` | Ejecuta `php artisan key:generate`. |
| `Can't find model 'es_core_news_sm'` | Solo lo usa `evaluacion.py`: instala `requirements-dev.txt` con el entorno virtual activo. |
| En Railway el chatbot se reinicia solo (*Out of memory*) | BETO ocupa unos 840 MB de RAM: el plan Free (0,5 GB) no alcanza y el trial (1 GB) queda justo; usa el plan Hobby y un solo proceso de `uvicorn` (sin `--workers`). |
