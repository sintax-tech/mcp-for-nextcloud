<div align="center">

# MCP for Cloud

**Una aplicación nativa de Nextcloud que convierte tu Nextcloud en un servidor MCP.**
Deja que Claude y otros clientes MCP trabajen con tus archivos, notas, calendarios, contactos, tareas, Deck, Talk, Mail, Tables, Forms, Polls y Collectives, cada persona con sus propios permisos, y nada sale del servidor que la administración no haya permitido.

[![Tests](https://github.com/sintax-tech/mcp-for-nextcloud/actions/workflows/tests.yml/badge.svg)](https://github.com/sintax-tech/mcp-for-nextcloud/actions/workflows/tests.yml)
[![Nextcloud 34–35](https://img.shields.io/badge/Nextcloud-34--35-0082c9?logo=nextcloud&logoColor=white)](https://nextcloud.com)
[![App Store de Nextcloud](https://img.shields.io/badge/App%20Store-mcp-0082c9?logo=nextcloud&logoColor=white)](https://apps.nextcloud.com/apps/mcp)
[![PHP 8.2+](https://img.shields.io/badge/PHP-8.2%2B-777bb4?logo=php&logoColor=white)](https://www.php.net)
[![MCP](https://img.shields.io/badge/MCP-2025--06--18%20%7C%202026--07--28-111)](https://modelcontextprotocol.io)
[![Licencia: AGPL-3.0](https://img.shields.io/badge/License-AGPL--3.0-blue)](#licencia)
[![XERJ Corpus Hub contributor](https://hub.xerj.org/contributors/jhowjaw/badge.svg)](https://hub.xerj.org/contributors/jhowjaw)

[English](README.md) · [Português (Brasil)](README.pt-BR.md) · [Deutsch](README.de.md) · Español

</div>

---

## Índice

- [Novedades de la 1.6.0](#novedades-de-la-160) · [Por qué](#por-qué) · [Funciones](#funciones)
- [Requisitos](#requisitos) · [Instalación](#instalación) · [Conectar un cliente](#conectar-un-cliente)
- [Seguridad](#seguridad) · [Desarrollo](#desarrollo)
- [Registro de cambios](#registro-de-cambios) · [Licencia](#licencia) · [Créditos](#créditos)

## ✨ Novedades de la 1.6.0

- **Archivos:** `files_hash` devuelve MD5 y SHA-256, la lectura cubre texto de ODS, XLSX y PPTX, y los adjuntos del chat se pueden guardar como archivos.
- **Edición de Office:** reemplazar texto en DOCX/PPTX y establecer celdas en XLSX dentro de Nextcloud con `files_replace`.
- **Tareas:** recordatorios relativos a la fecha de vencimiento o inicio, o a una hora fija.
- **Calendario:** invitar a personas sin cuenta por correo electrónico (`calendar.external_guests`).
- **Deck:** clonar una tarjeta y leer su color.
- **Mail y notificaciones:** enviar una notificación a ti mismo; listar, buscar y establecer etiquetas de Mail.
- **Permisos:** nueva estructura de niveles para Archivos, Calendario y Mail con migración única y aviso de revisión del administrador.

[Cambios completos](CHANGELOG.md) · Versiones anteriores: [Historial](HISTORY.es.md)

## 🎯 Por qué

Los asistentes de IA rinden más cuando alcanzan las herramientas que un equipo ya usa. Conectarlos a Nextcloud suele exigir scripts con contraseñas compartidas, tokens de API amplios o datos copiados a otro sitio. **MCP for Cloud** se ejecuta **dentro** de tu Nextcloud:

- **Una URL por instancia.** `https://cloud.example.com/apps/mcp/`. Sin subdominio, sin servicio extra, sin Node/Docker/AppAPI.
- **Inicio de sesión con Nextcloud.** Clientes como claude.ai usan OAuth («Iniciar sesión»): la persona entra en su propio Nextcloud y pulsa **Permitir**. Las contraseñas de aplicación (HTTP Basic) siguen valiendo para otros clientes.
- **La administración mantiene el control.** Interruptor del servicio, elegibilidad por usuario, **matriz usuario × permiso** y **permisos por grupo nativo de Nextcloud**. La lectura está activada de forma predeterminada para quien puede conectar; cada escritura, movimiento, eliminación, transferencia, restauración o uso compartido está **apagado hasta que la administración lo concede**. Compartir un archivo y crear un enlace público son dos permisos distintos. Los grupos solo conceden permisos; las excepciones individuales (`Permitir` o `Denegar`) siempre prevalecen.
- **Las ACL de Nextcloud se aplican siempre.** La aplicación nunca amplía lo que una persona ya puede hacer en Nextcloud. Un alcance opcional por recurso permite a la administración limitar el acceso MCP de una persona a carpetas, calendarios y listas de tareas concretos, editado en la propia página de administración.
- **Excluir archivos sensibles del acceso MCP por etiqueta del sistema.** La administración puede elegir etiquetas del sistema (se aconsejan las restringidas o invisibles) para que los archivos y carpetas etiquetados queden por completo invisibles a las herramientas y los recursos de este conector MCP, incluido todo lo que hay bajo una carpeta etiquetada (las herramientas del registro del servidor solo mientras «Ocultar el texto de los mensajes del registro» está activado). Mientras haya una etiqueta de exclusión configurada, compartir una carpeta, crear un enlace público de carpeta, copiar una carpeta y mover una carpeta a otro directorio se rechazan en MCP para que un descendiente oculto no quede expuesto de forma indirecta. En caso de duda, se oculta: si falla la consulta de una etiqueta, el elemento sigue oculto. Las copias de seguridad que hace la aplicación reciben la etiqueta antes de recibir ningún contenido.

## 🧰 Funciones

| Módulo | Lectura | Escritura (cada una necesita una autorización del administrador) |
|---|---|---|
| **Archivos** | listar, buscar (nombre/contenido/etiquetas/fecha), vistas previas, leer texto (TXT/MD, PDF, DOCX, ODT, ODS, XLSX, PPTX), versiones, etiquetas, comentarios, favoritos | editar texto, organizar carpetas, compartir y enlaces públicos, eliminar (opt-in separado), restaurar versiones, edición de Office, hash, guardar adjuntos del chat |
| **Notas** | listar, leer, buscar | crear, editar, mover, eliminar |
| **Calendario** | listar calendarios y eventos (series, zonas horarias, suscripciones) | crear, editar, mover, eliminar, transferir, invitados externos — cada una devuelve primero un plan |
| **Contactos** | listar libretas de direcciones, buscar, leer contactos | crear, editar, eliminar (con copia de seguridad verificada) |
| **Tareas** | listar listas de tareas y tareas VTODO | crear, editar, completar, eliminar, recordatorios |
| **Deck** | tableros, columnas, tarjetas, etiquetas, archivos asociados, seguimiento | crear, editar, mover, eliminar tarjetas, gestionar y clonar etiquetas, crear tableros y listas |
| **Registro del servidor** | listar y resumir `nextcloud.log` (autorizado por el administrador, enmascarado) | — (solo lectura) |
| **Talk** | conversaciones y mensajes | responder, mensaje directo, compartir o citar un archivo, crear una conversación — plan + confirmación |
| **Tables** (opcional) | tablas, vistas, columnas, filas autorizadas | editar filas, esquema, compartir o revocar acceso |
| **Forms** (opcional) | estructura, enlaces, respuestas autorizadas | crear formularios, editar preguntas y opciones puntualmente |
| **Polls** (opcional) | encuestas, opciones, votos, resultados, enlaces | crear, configurar, opciones, compartir, invitar |
| **Collectives** (opcional) | listar, leer y buscar páginas, listar miembros | crear, editar, mover páginas, crear un colectivo, gestionar miembros |
| **Mail** (opcional) | cuentas, carpetas, mensajes, hilos, texto de adjuntos | indicadores, mover, borradores (incl. HTML), enviar, guardar adjuntos, etiquetas — plan + confirmación |
| **Actividad** (opt-in) | tu propio feed de actividad | — (solo lectura) |
| **Notificaciones** (opt-in) | tus propias notificaciones | descartar, enviar una notificación a ti mismo |
| **Disponibilidad** (opt-in) | libre/ocupado y horas sugeridas, tu propia ausencia | establecer tu propia ausencia |
| **Estado de usuario** (opt-in) | tu propio estado | establecer tu propio estado |
| **Rutinas** (opt-in) | dossier de solo lectura de una reunión | crear una sala de Talk, agenda, evento y tarjeta de Deck |

Además:

- **Confirmación antes de cada escritura:** una herramienta que cambia datos solo se ejecuta con `confirm: true`; sin él, el servidor devuelve el plan y no cambia nada. No se guarda ningún estado de aprobación en el servidor.
- **Recursos MCP** (`mcp://guide`, `nc://files/{path}`, `nc://notes/{id}`), filtrados por los permisos del usuario y con fallo cerrado.
- **`mcp_guide`:** el modelo puede preguntar al servidor qué hace cada herramienta, sus parámetros, límites y confirmaciones; títulos de herramientas descriptivos y anotaciones MCP en el cliente.
- **Confirmaciones de seguridad** para recursos de otras personas (`confirm_shared: true`); las herramientas de apps desactivadas se ocultan.
- **IU localizada** (inglés, portugués de Brasil, español, alemán); ambas eras del protocolo MCP en un solo endpoint.

[Referencia completa de funciones, modelo de permisos y detalles de seguridad](docs/es/features.md)

## ✅ Requisitos

- Nextcloud **34 y 35** son compatibles con la versión 1.6.0. La aplicación aún se instala en **32 a 35** (`info.xml` no cambia) y conserva su código existente para 32/33, pero nada nuevo apunta a 32 o 33 y la CI prueba solo 34 y 35; las menciones a 32/33 en otras secciones describen ese código existente. Las pruebas de contrato de la API comprueban la compilación más antigua de 34 y de 35, con el Deck y el Talk correspondientes, hasta Deck 1.19 y Talk 25 en 35
- PHP **8.2+** con `zip`, `mbstring` y `dom`
- Aplicaciones opcionales, solo para sus propias herramientas (ocultas mientras la aplicación está desactivada): Notes, Calendar, Contacts, Deck, Talk (`spreed`), Versiones (`files_versions`, obligatorio para editar), Archivos eliminados (`files_trashbin`, obligatorio para eliminar)
- Deck y Talk son opcionales: sus herramientas aparecen solo cuando la aplicación está activada en una versión admitida; una versión anterior cuenta como desactivada, sus herramientas permanecen ocultas y la página de administración dice qué versión las devuelve
- Versiones mínimas opcionales: Mail **5.0.0** (texto de adjuntos **5.10.11**), Tables **1.0.0**, Forms **5.3.0**, Polls **8.6.3**, Collectives **4.4.0** (NC34), **4.5.0** (NC35), antes de **4.8.0**; crear colectivos y gestionar miembros requieren Equipos (Circles) de la misma versión. La app debe estar activa para el actor; APIs incompatibles/no disponibles deniegan acceso. Pins y límites en el [README técnico](mcp/README.md).

## 📦 Instalación

**Desde la App Store (recomendado).** Como administrador, abre *Aplicaciones*, busca **MCP for Cloud** y pulsa **Descargar y activar**. Desde un terminal, el equivalente es `sudo -u www-data php /var/www/nextcloud/occ app:install mcp`. El paquete de la tienda está firmado, y las actualizaciones llegan por el actualizador normal de aplicaciones de Nextcloud.

**Compilación manual (alternativa, para desarrollo).**

1. **Construye el paquete** (en cualquier máquina con PHP y Composer):

   ```bash
   cd mcp
   ./scripts/package.sh          # creates build/mcp-<version>.tar.gz
   ```

   El script empaqueta solo archivos de producción y comprueba el archivo, incluidos los metadatos de macOS (`._*`), las carpetas extra de primer nivel y los recursos que faltan.

2. **Cópialo y actívalo en el servidor:**

   ```bash
   scp build/mcp-<version>.tar.gz user@server:/tmp/
   ssh user@server
   sudo tar -xzf /tmp/mcp-<version>.tar.gz -C /var/www/nextcloud/apps/
   sudo chown -R www-data:www-data /var/www/nextcloud/apps/mcp
   sudo -u www-data php /var/www/nextcloud/occ app:enable mcp
   ```

   Ajusta las rutas y el usuario del servidor web a tu entorno. Con Docker, ejecuta `occ` dentro del contenedor.

Después, **configura** en *Ajustes de administración → MCP for Cloud* (la aplicación tiene una entrada propia, con icono, en el menú de ajustes): enciende el servicio, marca quién puede conectar (de forma individual o por grupo nativo de Nextcloud), concede permisos de escritura donde hagan falta y selecciona las etiquetas del sistema que excluyen archivos sensibles del acceso MCP (restringir a una persona a carpetas, calendarios y listas de tareas concretos se describe en [Alcance de recursos](#alcance-de-recursos)). La página tiene cinco pestañas, cada una con su propia dirección: **Vista general** (extremo para copiar, interruptor del servicio, versión de la aplicación, usuarios elegibles y conectados, conexiones activas y el límite de subida del checkout editable en MiB, junto al techo `post_max_size` de PHP), **Acceso y permisos** (la matriz de **Permisos** — con búsqueda, grupo, filtros de «quién puede conectar / conectado» y por aplicación, una columna fija de nombres, un nivel por módulo en cada celda (Ninguno, Leer, Editar, Total, con una vista de Operaciones), solo las excepciones reales marcadas, un menú de acciones por fila, una barra de selección que cambia a varias personas tras una confirmación que cuenta quién cambia, «Deshacer» durante 10 segundos y paginadores arriba y abajo — y el editor de **Permisos de grupo** para conceder *Puede conectar* y operaciones de módulo a grupos nativos de Nextcloud con una vista previa antes de guardar; con el restablecimiento de las excepciones individuales a la herencia de los grupos (vista previa, deshacer) y un **Inspector de acceso**, consulta [Excepciones individuales, restablecimiento y el inspector de acceso](#excepciones-individuales-restablecimiento-y-el-inspector-de-acceso); y el editor de **Alcance de recursos**, con la restricción de una persona a carpetas, calendarios y listas de tareas, consulta [Alcance de recursos](#alcance-de-recursos)), **Clientes y conexiones** (clientes OAuth y conexiones activas), **Protección de datos** (**Excluidos del acceso MCP**, las etiquetas del sistema que excluyen archivos) y **Avanzado** (**Registro del servidor**: los grupos cuyos miembros pueden leerlo además de los administradores, **Privacidad del registro**: el interruptor que oculta el texto de los mensajes del registro mientras hay archivos excluidos por etiquetas, y **OCR**).

Los grupos con acceso al registro del servidor, los permisos de grupo, las revisiones de política y los alcances por recurso se guardan en las tablas versionadas propias de la aplicación, creadas automáticamente por sus migraciones nativas sin ningún comando de terminal. Los grupos del registro que ya estaban en appconfig se importan en la primera lectura. Las API de administración devuelven `version`/`revision` en GET y lo exigen en las escrituras; los guardados obsoletos reciben 409 sin sobrescribir cambios concurrentes.

## 🔌 Conectar un cliente

Cada cliente habla con la misma URL, `https://cloud.example.com/apps/mcp/`, y se autentica como la persona que lo usa, con los permisos de esa persona. Solo cambia el paso de autenticación:

| Cliente | Autenticación | Qué tiene que hacer antes la administración |
|---|---|---|
| **Claude** — claude.ai, Claude Desktop, Cowork, Claude Code | OAuth **Iniciar sesión**, identidad publicada de Claude (CIMD) | Nada: `claude.ai` está permitido de forma predeterminada |
| **ChatGPT** | OAuth **Iniciar sesión**, identidad publicada de OpenAI (CIMD) | Nada: `chatgpt.com` está permitido de forma predeterminada |
| **Gemini CLI** | OAuth con el cliente nativo integrado de la aplicación | Marcar **Permitir programas locales** y copiar el `client_id` |
| **Harness autoalojado** que acepta un `client_id` y vuelve a su propio dominio | OAuth con un cliente autoalojado que añade la administración | **Añadir cliente** en *Clientes autoalojados*: ponerle nombre, listar la URI de redirección del harness y copiar su `client_id` |
| **Cualquier otro cliente MCP** | Contraseña de aplicación (HTTP Basic) | Nada |

### Claude (claude.ai, Claude Desktop, Cowork y Claude Code)

1. *Ajustes → Connectors → Añadir un conector personalizado*.
2. URL: `https://cloud.example.com/apps/mcp/`.
3. Autenticación: **Iniciar sesión** (OAuth), cliente: **identidad publicada de Claude** (CIMD). No hacen falta cabeceras.
4. **Conectar**: se abre tu Nextcloud, inicias sesión y pulsas **Permitir**.

`claude.ai` está en los hosts de clientes permitidos desde el primer momento, así que no hay que cambiar nada en el servidor. Si una administración estrechó esa lista, Claude se rechaza con `invalid_client` antes incluso de que se abra la página de inicio de sesión: pídele que vuelva a poner `claude.ai` en *Ajustes de administración → MCP for Cloud → Clientes OAuth → Hosts de clientes permitidos*.

### ChatGPT

1. En ChatGPT, añade un conector nuevo para un servidor MCP y pega `https://cloud.example.com/apps/mcp/` como URL.
2. Autenticación: **Iniciar sesión** (OAuth). ChatGPT se identifica con el documento de identidad de cliente publicado en `chatgpt.com`; la aplicación descarga ese documento para conocer las URI de redirección que registró. Sin cabeceras y sin contraseña de aplicación.
3. **Conectar**: se abre tu Nextcloud, inicias sesión y pulsas **Permitir**.

`chatgpt.com` está permitido de forma predeterminada, así que una instalación que nunca se configuró ya acepta ChatGPT. Si una administración estrechó la lista a otros hosts, ChatGPT se rechaza con `invalid_client` antes de que se abra la página de inicio de sesión: pídele que vuelva a añadir `chatgpt.com` en *Ajustes de administración → MCP for Cloud → Clientes OAuth → Hosts de clientes permitidos*.

### Gemini CLI

Dos pasos, uno de la administración y otro de la persona, sin terminal en el servidor.

**Administración** — *Ajustes de administración → MCP for Cloud → Clientes OAuth*:

1. Marca **Permitir programas locales (cliente nativo)**. Está apagado de forma predeterminada.
2. La sección muestra entonces el `client_id` para copiar — `nextcloud-mcp-native` — y las URI de redirección que acepta.

**Usuario** — crea o edita `~/.gemini/settings.json` en tu propia máquina:

```json
{
  "mcpServers": {
    "nextcloud": {
      "url": "https://cloud.example.com/apps/mcp/",
      "oauth": {
        "clientId": "nextcloud-mcp-native"
      }
    }
  }
}
```

3. En Gemini CLI, ejecuta `/mcp auth` (o `/mcp auth nextcloud`).
4. Tu Nextcloud se abre en el navegador: inicia sesión y pulsa **Permitir**. Gemini CLI escucha en un puerto libre que ella misma eligió, así que el navegador vuelve a `http://localhost:<port>/oauth/callback`. La aplicación acepta `http://localhost/oauth/callback`, `http://127.0.0.1/oauth/callback` y `http://[::1]/oauth/callback`, e ignora el puerto en direcciones de loopback (RFC 8252 7.3), de modo que el puerto aleatorio sigue coincidiendo.

Por qué un cliente integrado: Gemini CLI no publica un documento de identidad de cliente, así que la aplicación incluye un cliente público fijo para programas locales. Su id es el mismo para todos en la instancia, y eso es seguro porque por sí solo no concede nada: el inicio de sesión, la elegibilidad, la conexión personal, los permisos de la administración, la pantalla de consentimiento y PKCE siguen aplicándose. Apagar el interruptor también impide que el cliente canjee un código de autorización y renueve un token.

### Harnesses autoalojados (URI de redirección propia)

Para un harness MCP que ejecutas tú (en tu propio dominio), que admite OAuth y deja escribir un `client_id`, pero no publica un documento de identidad de cliente propio. Un harness que sí publica uno solo necesita que su host se añada a **Hosts de clientes permitidos**.

**Administración** — *Ajustes de administración → MCP for Cloud → Clientes OAuth*:

1. En **Clientes autoalojados (URI de redirección personalizadas)**, pulsa **Añadir cliente**. No hay ninguno de forma predeterminada, y no se acepta ninguno hasta que se añade uno.
2. Ponle un **Nombre**, por ejemplo `QwenPaw`. Las personas ven este nombre en la pantalla de consentimiento («¿Permitir a QwenPaw acceder a MCP con tu cuenta?») y en sus conexiones. Tiene que ser único y de 64 caracteres como máximo.
3. En **URI de redirección aceptadas**, escribe la URL de retorno del harness, una por línea, exactamente como el harness la envía (por ejemplo `https://harness.example.com/oauth/callback`), y pulsa **Guardar**. Cada una tiene que ser una URI `https` absoluta, sin nombre de usuario, `*` ni `#fragment`, de hasta 2000 bytes; el `http` simple solo se acepta para direcciones de loopback (`127.0.0.1`, `localhost`, `[::1]`). De 1 a 20.
4. Copia el `client_id` que aparece después de guardar, por ejemplo `nextcloud-mcp-custom-3f9c2a7b1d04`. Cada cliente recibe un id aleatorio propio, que no cambia al renombrarlo.

Añade un cliente por harness: cada uno tiene su nombre, sus URI de redirección, su ajuste **Activado** y su `client_id`, así que uno se puede apagar o eliminar sin tocar los demás. Como máximo 20 clientes.

**En el harness**: añade un servidor MCP con la URL `https://cloud.example.com/apps/mcp/`, elige OAuth y pon el id de cliente en el `client_id` copiado, sin secreto de cliente (es un cliente público con PKCE). Conectar abre tu Nextcloud: inicia sesión y pulsa **Permitir**; la pantalla de consentimiento muestra el nombre del cliente, dice que lo añadió tu administración y nombra el host al que vuelve.

La URI de redirección tiene que coincidir carácter por carácter con una URI de ese cliente: otra ruta, otra consulta, otro **puerto** (también en `127.0.0.1`, `localhost` y `[::1]`: registra `http://127.0.0.1:8080/cb` y solo vuelve el puerto 8080) o una barra final, o la URI de otro cliente, se rechaza antes de la página de inicio de sesión. Desmarcar **Activado**, eliminar el cliente o quitar una de sus URI revoca cada conexión, código y token de renovación de ese cliente, y solo de ese cliente (los demás clientes de las mismas personas siguen conectados): el cambio y la eliminación son un paso de todo o nada, así que si el servidor no puede eliminarlos el cambio tampoco se guarda. Una página de consentimiento que ya estaba abierta, un canje de código o una renovación que empezó antes del cambio nunca tiene éxito después, y un cliente que se vuelve a activar, o una URI que se vuelve a añadir, no recupera una conexión antigua ni una página de consentimiento antigua: hay que conectar de nuevo. Renombrarlo, añadir una URI o activarlo no cierra la sesión de nadie. Un guardado hecho desde una página desactualizada (otra ventana u otra administración guardó primero) se rechaza y la página se recarga, así que nunca puede volver a encender un cliente ni reponer una URI quitada. El `client_id` por sí solo no concede nada: el inicio de sesión, la elegibilidad, la conexión personal, los permisos de la administración, el consentimiento y PKCE siguen aplicándose.

### Administradores: clientes OAuth

*Ajustes de administración → MCP for Cloud → Clientes OAuth* decide qué clientes pueden conectar, sin ningún paso de terminal:

- **Hosts de clientes permitidos** — los hosts cuyo documento de identidad de cliente publicado la aplicación está dispuesta a descargar, separados por comas; de forma predeterminada `claude.ai` y `chatgpt.com`. Solo nombres de host exactos: sin `https://`, sin puerto, sin ruta, sin `*`, y tiene que quedar al menos un host. El host es el de la URL que el cliente usa como `client_id`. Guardar sustituye la lista entera. Quitar un host revoca sus conexiones existentes, páginas de consentimiento pendientes, códigos de autorización y tokens de acceso y renovación. Volver a añadirlo exige una nueva autorización; las credenciales antiguas siguen revocadas.
- **Permitir programas locales (cliente nativo)** — activa el cliente `nextcloud-mcp-native` descrito arriba y muestra el `client_id` y las URI de redirección aceptadas para copiar.
- **Clientes autoalojados (URI de redirección personalizadas)** — los clientes descritos arriba, cada uno con su nombre, el ajuste **Activado**, el `client_id` y las URI de redirección exactas a las que puede volver, puerto incluido.

En qué se distinguen las tres clases de cliente: un cliente que publica un documento de identidad (Claude, ChatGPT) tiene que tener su host en **Hosts de clientes permitidos**; el **cliente nativo** (Gemini CLI y otros programas locales) es un cliente fijo que solo puede volver a `http://localhost`, `http://127.0.0.1` o `http://[::1]` en `/oauth/callback` y puede elegir su puerto, porque no puede conocerlo de antemano (RFC 8252 7.3); un **cliente autoalojado** vuelve solo a las URI exactas que la administración registró para él y nunca recibe la excepción del puerto libre. Las contraseñas de aplicación (HTTP Basic) son independientes de todo cliente OAuth: eliminar un cliente no las revoca, y se revocan en *Ajustes personales → Seguridad*.

Estos controles son solo de administración y están protegidos contra CSRF, y avisan de un guardado rechazado. Una configuración que fijaste tú no la sobrescriben los valores predeterminados: un valor `oauth_client_hosts` guardado antes de 0.8.0 se sigue usando tal cual.

### Otros clientes MCP (contraseña de aplicación)

Crea una contraseña de aplicación en *Ajustes personales → Seguridad*, activa la conexión en *Ajustes personales → MCP for Cloud* y configura el cliente con la URL de arriba y autenticación HTTP Basic (`username:app-password`). Comprobación rápida:

```bash
curl -u 'alice:APP-PASSWORD' \
  -H 'Content-Type: application/json' -H 'Accept: application/json, text/event-stream' \
  -d '{"jsonrpc":"2.0","id":1,"method":"initialize","params":{"protocolVersion":"2025-06-18","capabilities":{},"clientInfo":{"name":"curl","version":"0"}}}' \
  https://cloud.example.com/apps/mcp/
```

### Revocar el acceso

- **Usuario**: *Ajustes personales → MCP for Cloud → Desconectar* bloquea la petición siguiente y revoca los tokens OAuth. La misma página lista los clientes OAuth propios de la persona (cliente, sesión iniciada, caduca) con **Revocar** en cada uno. Las contraseñas de aplicación se revocan en *Seguridad*.
- **Administración**: quita la elegibilidad (de forma individual o quitando el permiso de grupo o la pertenencia al grupo) o apaga el servicio. Las dos cosas se aplican en la petición siguiente. *Ajustes de administración → MCP for Cloud → Conexiones activas* lista cada conexión OAuth (usuario, cliente, sesión iniciada, caduca) y revoca una, o todas las de un usuario, de una vez; la persona puede volver a iniciar sesión mientras pueda conectar.

## 🔒 Seguridad

- **Inicia sesión con tu propia cuenta de Nextcloud** (OAuth para claude.ai y similares, contraseñas de aplicación para otros clientes) — sin contraseñas compartidas ni tokens amplios; nada sale de tu servidor que el administrador no haya permitido.
- **El administrador tiene el control:** interruptor del servicio, elegibilidad por usuario, matriz usuario × permiso y concesiones por grupo; cada escritura está desactivada hasta que se concede y las excepciones individuales prevalecen.
- **Las ACL de Nextcloud siempre se aplican;** un alcance por recurso opcional puede restringir el acceso, y las exclusiones por etiqueta del sistema ocultan los archivos sensibles por completo (fallo cerrado).
- **Nada se escribe sin tu confirmación explícita** (`confirm: true`); el servidor no guarda ningún estado de aprobación, token ni registro.

[Modelo de seguridad, garantías, límites y exclusiones en la referencia de funciones](docs/es/features.md#security)

## 🛠️ Desarrollo

Lee la [guía de contribución](CONTRIBUTING.es.md) (también en [English](CONTRIBUTING.md), [Deutsch](CONTRIBUTING.de.md), [Português (Brasil)](CONTRIBUTING.pt-BR.md)) antes de proponer un cambio sustancial. Inicio rápido: `cd mcp && composer install`. Documentación para desarrolladores: [docs/en/README.md](docs/en/README.md).

## 📜 Registro de cambios

Consulta [`CHANGELOG.md`](CHANGELOG.md).

## ⚖️ Licencia

AGPL-3.0-or-later, con el término adicional de atribución de la sección 7(b) en [NOTICE](NOTICE). La licencia completa está en [LICENSES/AGPL-3.0-or-later.txt](LICENSES/AGPL-3.0-or-later.txt). Conserva la atribución a Sintax en la página de administración, la documentación y los avisos de copyright al redistribuir o poner versiones modificadas a disposición por una red.

## 🙌 Créditos

El paquete incluye Smalot PdfParser, Symfony Polyfill Mbstring y el cargador automático de Composer. Versiones, licencias, copyright y dependencias de desarrollo están en [THIRD-PARTY-NOTICES.md](mcp/THIRD-PARTY-NOTICES.md).

**Contribuidores:**

- @Beluluz (borradores de correo HTML, [#30](https://github.com/sintax-tech/mcp-for-nextcloud/issues/30))
- @cfriedrichh (guardar adjuntos de correo en Archivos, [#36](https://github.com/sintax-tech/mcp-for-nextcloud/issues/36))
- @johkoenig (límite de lectura de archivos, ahora configurable, [#33](https://github.com/sintax-tech/mcp-for-nextcloud/pull/33); movimientos de carpetas de equipo, iconos del servidor y guía de sincronización de Mail, [#46](https://github.com/sintax-tech/mcp-for-nextcloud/pull/46), [#51](https://github.com/sintax-tech/mcp-for-nextcloud/pull/51), [#54](https://github.com/sintax-tech/mcp-for-nextcloud/pull/54), [#60](https://github.com/sintax-tech/mcp-for-nextcloud/pull/60); changelog en el gestor de apps, [#32](https://github.com/sintax-tech/mcp-for-nextcloud/issues/32))
- @marcjoancr (propuesta de arquitectura de módulos por capacidad, [#14](https://github.com/sintax-tech/mcp-for-nextcloud/pull/14))
- @matt-ek (traducción al alemán, [#10](https://github.com/sintax-tech/mcp-for-nextcloud/issues/10); auditoría de etiquetas ocultas, [#4](https://github.com/sintax-tech/mcp-for-nextcloud/issues/4))
- @michael-heuer (extracción de texto ODS, [#79](https://github.com/sintax-tech/mcp-for-nextcloud/pull/79))
- @mturgeonferland (subtareas en las herramientas de Tareas, [#18](https://github.com/sintax-tech/mcp-for-nextcloud/pull/18); base de código para el estado de tareas, [#29](https://github.com/sintax-tech/mcp-for-nextcloud/pull/29))
- @NightDragon1 (comprobación de visibilidad raíz, [#5](https://github.com/sintax-tech/mcp-for-nextcloud/pull/5))
- @nkboedecker (calendarios suscritos, [#51](https://github.com/sintax-tech/mcp-for-nextcloud/pull/51))
- @Roman991 (gestión de etiquetas de Deck, [#37](https://github.com/sintax-tech/mcp-for-nextcloud/pull/37))
- @Zegorax (clientes OAuth registrados por el administrador, [#8](https://github.com/sintax-tech/mcp-for-nextcloud/pull/8))

## Acerca de Sintax

Desarrollado y mantenido por [Sintax](https://sintax.tech).

- Sitio web: https://sintax.tech
- GitHub: https://github.com/sintax-tech
- Contacto: contato@sintax.tech
- Otras aplicaciones de Nextcloud de Sintax: [MCP for Cloud](https://apps.nextcloud.com/apps/mcp) · [Audiolog](https://apps.nextcloud.com/apps/audiolog)
