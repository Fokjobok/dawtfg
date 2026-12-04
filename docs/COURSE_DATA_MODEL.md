# Datos iniciales de cursos y especialidades

## Estructura interior: unidades y apartados

Los nombres visibles cambian a **Unidades → Apartados** el 28 de noviembre. Por compatibilidad, la unidad didáctica conserva la tabla/modelo `course_topics`/CourseTopic y el apartado conserva `course_units`/CourseUnit. No se renumeran IDs, se cambia de padre o se ejecuta una migración por este ajuste de etiquetas. En la descripción técnica siguiente, topics/units mantienen sus nombres originales; los contenidos educativos se añadirán dentro de los apartados en otra entrega.

`course_topics`: id, course_id (FK courses, cascade), title (hasta 150), position y timestamps. `course_units`: id, course_topic_id (FK course_topics, cascade), title (hasta 150), position y timestamps. Índices compuestos por padre/posición/ID. Relaciones Course::topics, CourseTopic::course/units y CourseUnit::topic. La migración aditiva no altera cursos existentes ni añade temario ficticio.

El temario se consulta paginado y solo desde el aula autorizada. Los servicios serializan mutaciones bajo bloqueo del usuario actor y curso, revalidan permisos y mantienen posiciones consecutivas (1…n). Los IDs no se renumeran. Las posiciones se validan en aplicación, sin afirmar una restricción SQL de unicidad o rango: el índice permite ordenar también por ID de forma determinista. El backend rechaza recursos de otro padre; no permite mover unidades entre temas ni temas entre cursos en esta entrega.

Equipo docente/Administrator crean, renombran y ordenan. Solo responsable o Administrator borran contenedores vacíos: tema con unidades bloqueado con 409. Los apartados ya contienen lecciones y su borrado exige que no exista ninguna. No se crean tablas vacías de actividades, intentos o progreso. Las FK cascade permiten retirar toda la estructura cuando se elimina un curso con la autorización vigente.

## Ficha pública individual

GET/HEAD `/api/v1/catalog/courses/{course}` reutiliza `Course::publiclyVisible()` y devuelve 404 para registros ausentes o fuera del catálogo, sin excepciones por rol. `PublicCourseDetailResource` amplía la representación pública con categoría superior nullable y colaboradores actuales ordenados, sin alterar el contrato de las tarjetas o la lectura privada de edición. Las identidades docentes reutilizan `PublicCoachResource`, incluidos avatar público y medallas de la especialidad sujetas a privacidad. No expone estado privado de inscripción ni permisos de gestión; no hay migraciones nuevas.

La organización prevista para los contenidos es Curso → Unidad → Apartado → elementos ordenados de vídeo, lección multimedia o cuestionario. Práctica y examen compartirán sistema de preguntas con configuración distinta que se concretará al implementarlo. Los contenedores de unidad y apartado ya existen; las primeras lecciones ya disponen de tabla y creación/consulta privadas de texto y vídeo. La lectura comparte el permiso del aula; los permisos de edición y eliminación por autor se incorporarán con esas operaciones.

El modelo organiza los cursos por especialidad y relaciona cada Coach con las materias que puede impartir. El esquema se reproduce mediante migraciones. La API permite crear cursos como borrador o publicado y consultar un catálogo público; React ofrece el formulario de creación y el catálogo de tarjetas en `/courses`.

## Tablas y decisiones

`specialties`: `id`, `name` (texto de hasta 100 caracteres, único), `created_at` y `updated_at`. Una especialidad puede agrupar varios cursos; cada curso tiene como máximo una especialidad. Se renombra la tabla anterior `categories` conservando filas e identificadores. La jerarquía superior añadida posteriormente se describe en Categorías administrables; no modifica los identificadores de especialidades.

`coach_specialty`: `coach_id` a `users.id` y `specialty_id` a `specialties.id`, con clave primaria compuesta para impedir asociaciones repetidas e índice por especialidad para buscar sus Coaches. Un Coach puede tener varias especialidades y cada especialidad varios Coaches. Al eliminar un usuario o especialidad sin cursos que lo impidan se eliminan sus asociaciones, sin borrar el otro extremo. No se añadieron datos de ejemplo ni se asignaron especialidades a las cuentas existentes.

`course_coach`: relación N:M de los Coaches adicionales de un curso. Contiene `course_id` a `courses.id` y `coach_id` a `users.id`, con clave primaria compuesta e índice por Coach. El responsable permanece únicamente en `courses.coach_id`; la API rechaza incluirlo también como adicional. Cada colaborador debe tener rol Coach y estar asignado a la especialidad del curso. Si se elimina un curso, se eliminan sus asociaciones; eliminar una cuenta colaboradora referenciada queda restringido. No se alteran las asignaciones existentes de responsables ni se inventan colaboradores para cursos anteriores.

`courses` conserva sus campos originales y añade:

| Campo | Tipo y valor inicial | Responsabilidad |
| --- | --- | --- |
| `id` | Clave primaria existente | Número estable compartido por catálogo y gestión; no se renumera tras borrar |
| `coach_id` | FK nullable a `users.id` | Coach responsable; no es necesariamente quien pulsa crear |
| `specialty_id` | FK nullable a `specialties.id` | Asignatura o videojuego del curso; sustituye `category_id` |
| `status` | `draft` por defecto; admite `draft` o `published` | Separar preparación y publicación |
| `price` | `DECIMAL(10,2)`, obligatorio, 0 por defecto; CHECK >= 0 | Importe en euros; cero significa gratuito |
| `cover_path` | Texto nullable, hasta 255 caracteres | Ruta interna de la portada en el disco privado local; no se expone en la API |
| `banner_path` | Texto nullable, hasta 255 caracteres | Imagen opcional 21:9 de la ficha, independiente de la portada; ruta privada no editable ni expuesta |
| `level` | Enum nullable: beginner, advanced, expert | Nivel del curso; null significa sin clasificar y conserva así los cursos anteriores |

Las FK admiten nulos para conservar cursos anteriores sin inventar responsables ni especialidades. POST `/api/v1/courses` permite crear a Coach y Administrator, con un responsable elegido de rol Coach y perteneciente a la especialidad. El creador Coach debe pertenecer también a esa especialidad; Administrator no necesita pertenecer a ella. Las FK por sí solas solo acreditan existencia. El responsable es único y puede haber varios Coaches adicionales de la misma especialidad. El estado inicial y su modificación posterior mediante PATCH admiten draft/published según los permisos de edición descritos más abajo.

Las eliminaciones de usuarios/especialidades referenciados por cursos se restringen: borrar una cuenta o especialidad no elimina cursos ni rompe referencias. No se añaden borrado lógico ni pagos. Las inscripciones gratuitas se describen más abajo. EUR es la moneda funcional acordada para esta primera versión; no hay conversión ni cobros. No se duplica el precio con un booleano `is_free`.

Relaciones Eloquent utilizadas en pruebas: `User::specialties()`, `Specialty::coaches()` y `Course::additionalCoaches()` con belongsToMany; `Specialty::courses()` con hasMany; `Course::specialty()` y `Course::coach()` con belongsTo. `Specialty::coaches()` filtra por rol Coach, incluso si una asociación errónea de un Student se insertara directamente en la base. El filtro de lectura no sustituye la autorización de escritura del servidor. El precio del modelo Course se convierte a decimal de dos posiciones.

```mermaid
erDiagram
    USERS o|--o{ COURSES : coach_id
    SPECIALTIES o|--o{ COURSES : specialty_id
    SPECIALTY_CATEGORIES o|--o{ SPECIALTIES : category_id
    SPECIALTY_CATEGORIES {
        bigint id PK
        string name UK
        timestamp created_at
        timestamp updated_at
    }
    USERS ||--o{ COACH_SPECIALTY : coach_id
    SPECIALTIES ||--o{ COACH_SPECIALTY : specialty_id
    COURSES ||--o{ COURSE_COACH : course_id
    COURSES ||--o{ COURSE_TOPICS : course_id
    COURSE_TOPICS ||--o{ COURSE_UNITS : course_topic_id
    COURSE_UNITS ||--o{ LESSONS : course_unit_id
    USERS |o--o{ LESSONS : author_id
    LESSONS ||--o{ LESSON_IMAGES : lesson_id
    LESSON_IMAGES {
        bigint id PK
        bigint lesson_id FK
        varchar path
        varchar alt
        integer position
        timestamp created_at
        timestamp updated_at
    }
    LESSONS {
        bigint id PK
        bigint course_unit_id FK
        bigint author_id FK
        varchar title
        text body
        varchar body_format
        json content_blocks
        varchar video_url
        integer position
        timestamp created_at
        timestamp updated_at
    }
    COURSE_TOPICS {
        bigint id PK
        bigint course_id FK
        varchar title
        integer position
        timestamp created_at
        timestamp updated_at
    }
    COURSE_UNITS {
        bigint id PK
        bigint course_topic_id FK
        varchar title
        integer position
        timestamp created_at
        timestamp updated_at
    }
    USERS ||--o{ COURSE_COACH : coach_id
    USERS ||--o{ ENROLLMENTS : user_id
    COURSES ||--o{ ENROLLMENTS : course_id
    SPECIALTIES ||--o{ MEDALS : specialty_id
    MEDALS ||--o{ MEDAL_USER : medal_id
    USERS ||--o{ MEDAL_USER : user_id
    MEDALS {
        bigint id PK
        string name
        bigint specialty_id FK
        string image_path
        timestamp created_at
        timestamp updated_at
    }
    MEDAL_USER {
        bigint user_id PK,FK
        bigint medal_id PK,FK
        timestamp created_at
        timestamp updated_at
    }
    ENROLLMENTS {
        bigint id PK
        bigint user_id FK
        bigint course_id FK
        smallint featured_order
        timestamp created_at
        timestamp updated_at
    }
    COURSES {
        bigint id PK
        bigint coach_id FK
        bigint specialty_id FK
        varchar title
        text description
        varchar status
        decimal price
        varchar cover_path
        varchar banner_path
        varchar level
    }
    SPECIALTIES {
        bigint id PK
        varchar name UK
    }
    COACH_SPECIALTY {
        bigint coach_id PK,FK
        bigint specialty_id PK,FK
    }
    COURSE_COACH {
        bigint course_id PK,FK
        bigint coach_id PK,FK
    }
```

## Migraciones y comprobaciones

### Creación de cursos

El nivel se guarda mediante `CourseLevel`: beginner (principiante), advanced (avanzado) o expert (experto). POST acepta `level` opcional por compatibilidad con el formulario anterior; cuando se incluye se valida como uno de esos tres valores. Omitirlo guarda null, sin elegir un nivel por defecto. Las respuestas de creación y catálogo incluyen level como cadena o null. La migración conserva los cursos existentes sin clasificarlos automáticamente; sus docentes autorizados o Administrator pueden asignarlo posteriormente con PATCH courses/{course}.

POST `/api/v1/courses` requiere sesión Coach o Administrator y CSRF. Recibe `title` (obligatorio, hasta 255 caracteres), `description` (obligatoria, hasta 10000), `specialty_id` y `price` (0 a 99999999.99 EUR, máximo dos decimales con punto). `coach_id` permite elegir al responsable y es obligatorio para Administrator; para Coach es opcional y, si se omite, se utiliza el usuario de sesión por compatibilidad con la primera versión. El responsable elegido debe ser Coach de la especialidad. `additional_coach_ids` es opcional, con hasta tres identificadores distintos de otros Coaches de la especialidad, sin repetir al responsable. El creador puede incluirse como colaborador si elige a otra persona como responsable. `status` es opcional, admite únicamente draft/published y conserva draft si se omite. Student recibe 403. Se elige al crear; no se publican automáticamente los borradores existentes.

La creación admite JSON sin portada y `multipart/form-data` con un archivo opcional `cover`. Devuelve 201 con `data`: id, título, descripción, responsable, especialidad, estado, nivel, precio como cadena con dos decimales, `additional_coaches` (id/nombre) ordenados por nombre/id y `cover_url` (URL relativa protegida o null). Location señala ahora la URI privada GET courses/{course}; no amplía los permisos de acceso. El contrato está en [OpenAPI](../backend/openapi.json).

GET/HEAD `/api/v1/specialties` permite ahora al Coach consultar únicamente sus especialidades asignadas, con la paginación existente. Administrator conserva el catálogo completo y la creación de especialidades; Student sigue sin acceso. Un Coach sin asignaciones recibe una lista vacía y no puede crear un curso hasta que se le asigne una especialidad.

GET/HEAD `/api/v1/specialties/{specialty}/coaches` permite consultar candidatos tras elegir especialidad. El Coach solo consulta grupos a los que pertenece; ahora la lista incluye a todos sus Coaches, también al usuario de sesión si está asignado, para permitir elegir responsable. Administrator consulta cualquier especialidad; Student no tiene acceso. Devuelve únicamente id/nombre con paginación y orden nombre/id, sin correos ni otros datos privados. Una especialidad inexistente devuelve 404 y una ajena al Coach devuelve 403. El frontend debe excluir al responsable elegido de la selección de colaboradores.

La transacción de creación bloquea las filas del creador, el responsable y los colaboradores por id ascendente, igual que la edición administrativa, y vuelve a comprobar roles y pertenencia. Así, las operaciones HTTP no pueden quitar una asignación o cambiar el rol entre la comprobación y el guardado del curso. La edición administrativa tampoco puede retirar roles/especialidades que usan los cursos como responsable o colaborador.

### Consulta y edición privadas

GET/HEAD `/api/v1/teaching/courses` lista los cursos del Coach como responsable o colaborador; Administrator consulta todos, incluidos borradores. GET/HEAD `/api/v1/courses/{course}` devuelve un curso editable. ManagedCourseResource añade responsable/especialidad con id/nombre (null si faltan en una fila heredada) y las capacidades can_change_responsible/can_delete. No expone correos ni rutas de disco. Las respuestas son privadas y no almacenables; Student, visitantes y Coaches no participantes no obtienen estos datos.

PATCH `/api/v1/courses/{course}` requiere sesión y CSRF. Responsable, colaboradores y cualquier Administrator pueden cambiar título, descripción, nivel, precio, estado, especialidad, colaboradores y portada. La identidad protegida es el responsable actual; no se conserva otra cuenta de creador histórico. Un colaborador no puede sustituir al responsable; solo el responsable actual o Administrator pueden hacerlo. El responsable permanece separado de additional_coach_ids y vaciar esa lista no lo elimina. Un colaborador puede quitarse a sí mismo, tras lo que pierde acceso privado si no tiene otro permiso.

El editor Coach debe pertenecer a la especialidad de destino. El responsable y todos los colaboradores resultantes deben ser Coaches asignados a ella; el cambio de materia no altera automáticamente el equipo. Omitir una propiedad conserva su valor. Cuando se incluyen level, coach_id o specialty_id, no se admiten nulos o vacíos. Administrator puede corregir asignaciones heredadas incompletas enviando un equipo válido.

CourseUpdateService bloquea por id ascendente a editor y docentes anteriores/nuevos antes de bloquear el curso. Revalida autorización, roles y pertenencia con los registros actuales. Si el equipo cambia entre la lectura inicial y el bloqueo, responde 409 para recargar; no añade bloqueo optimista de todos los campos ni promete detectar una edición previa de texto. El borrado de cursos tiene una autorización independiente. Las inscripciones y primeras lecciones se describen más abajo; los cobros siguen pendientes.

### Almacenamiento de la portada

Para editar sin archivo se utiliza PATCH JSON; para reemplazar la portada se envía POST multipart a la misma URI con _method=PATCH y CSRF. En multipart, additional_coach_ids admite los elementos de array habituales o una cadena JSON de hasta 4096 bytes (incluido [] para vaciar colaboradores junto con el archivo). La lista decodificada conserva el límite de tres colaboradores y las validaciones de asignación. remove_cover=true retira la portada; no se combina con cover. La ruta interna no es editable.

El reemplazo se almacena con nombre generado y el archivo anterior se elimina después de guardar la transacción. Si falla el guardado, el archivo anterior sigue disponible y se elimina el nuevo. Los fallos excepcionales de limpieza se registran sin ocultar el error original ni convertir un guardado confirmado en fallo. No se afirma atomicidad distribuida frente a caídas del proceso o una transacción externa que envolviera el servicio.

`cover` admite contenido JPG/JPEG, PNG o WebP, hasta 2048 KiB, 4096 píxeles de ancho y 2048 de alto. Son máximos independientes: no se exigen dimensiones exactas ni una relación de aspecto fija. Se validan archivo, MIME de contenido, formato de imagen, tamaño y dimensiones; SVG se rechaza. No se instala GD ni se procesa/reescala la imagen en esta entrega. Las portadas existentes se conservan; el nuevo límite se aplica a nuevas subidas. El nombre original no se utiliza para almacenar: Laravel genera el nombre en `storage/app/private/courses/covers`, dentro del volumen de storage existente. No se requiere enlace público ni cambio de Nginx. La configuración local conserva `serve=false` y no se habilita una ruta genérica de archivos.

GET/HEAD `/api/v1/courses/{course}/cover` permite lectura sin sesión cuando el curso es visible en el catálogo público. Para borradores o cursos con asignaciones incompletas, mantiene acceso solo a Administrator y al Coach responsable/colaborador: 401 sin sesión o 403 sin permiso. Ser creador de un curso para otro Coach no concede lectura privada adicional si no se participa. Devuelve MIME real con `nosniff`, disposición inline y `Cache-Control: no-store, private`; ausencia de curso/archivo devuelve 404. `cover_path` no se expone. Las copias de storage/app ya incluyen estas imágenes y no se habilita un directorio público genérico.

El archivo y la base de datos no comparten transacción: si falla la inserción tras almacenar la portada, se revierte la base y se elimina el archivo en el manejo de error. Un fallo excepcional de limpieza se registra para revisión, sin ocultar el error original. Una caída abrupta del proceso durante esa ventana aún puede dejar un archivo huérfano; no se afirma atomicidad distribuida. Los límites actuales del runtime comprobado son upload_max_filesize=2M, post_max_size=8M y Nginx 10m; los rechazos de infraestructura pueden ocurrir antes de la validación Laravel y no equivalen al error de campo 422.

El Coach secundario no puede eliminar el curso. Las lecciones permiten creación, consulta, edición y eliminación. Responsable actual/Administrator gestionan todas; colaboradores actuales solo editan/eliminan sus propias lecciones. LessonPolicy y LessonMutationService revalidan esa responsabilidad y autoría; el autor no se modifica al guardar.

En React se elige primero una especialidad, después su responsable y los colaboradores opcionales; al cambiar de especialidad se descartan las selecciones anteriores. Gratuito/de pago es un control de interfaz: el envío se normaliza a price=0 para gratuito y a un importe positivo para de pago. No se añade otro indicador de gratuidad a la base de datos. El formulario exige elegir un nivel y permite seleccionar el estado inicial y una portada opcional; envía FormData sin fijar Content-Type para que el navegador genere el boundary y muestra los errores por campo. La API conserva la posibilidad de omitir level para clientes anteriores. Tras guardar, se reinicia el formulario y se confirma el estado devuelto por el servidor.

### Catálogo público para tarjetas

GET/HEAD `/api/v1/courses` no exige sesión. Devuelve solo publicados con especialidad existente y responsable de rol Coach asignado a esa especialidad, mediante el scope Eloquent `publiclyVisible`, compartido con el permiso de lectura pública de portadas. Los cursos heredados incompletos permanecen fuera del catálogo hasta tener asignaciones válidas. Ni un rol privilegiado ni parámetros adicionales de consulta amplían el catálogo a borradores.

PublicCourseResource expone únicamente id, título, descripción, precio decimal, especialidad (id/nombre), responsable (id/nombre) y cover_url o null. No expone correos, rutas de disco, otros datos de usuarios o listas privadas de colaboradores. Paginación page >= 1 y per_page de 1 a 100, predeterminado 20, orden por id descendente, con data/links/meta. La respuesta no es almacenable. La gestión privada extendida queda para después.

La representación pública añade level (cadena o null). El catálogo admite filtros exactos `filter[specialty_id]` y `filter[level]`, combinables y anteriores a la paginación. Sin filtro de nivel aparecen también los cursos sin clasificar. Los filtros no permiten leer borradores ni cursos con asignaciones inválidas. El orden sigue siendo id descendente; no existe todavía una fecha de publicación independiente ni una ordenación configurable.

GET/HEAD `/api/v1/catalog/specialties` ofrece las opciones públicas del filtro: especialidades con cursos visibles, sin duplicados, id/nombre únicamente, orden por nombre/id y paginación habitual. No amplía el acceso al catálogo administrativo de especialidades. La interfaz prevista mantiene un único listado general con filtros opcionales de especialidad y nivel, sin separar los resultados en secciones por videojuego.

La página pública `/courses` consulta doce cursos por página y muestra tarjetas con portada, título, descripción, especialidad, responsable y precio/gratuidad. Incluye filtro de nivel, estados de carga, error y catálogo vacío, además de navegación entre páginas cuando corresponde; cambiar el nivel reinicia la página a 1. Los borradores conservan su estado y no aparecen en el catálogo. El editor protegido `/courses/:courseId/edit` carga el curso y permite cambiar su nivel mediante PATCH, con errores por campo y bloqueo durante el envío. La ampliación del editor a los demás campos y su entrada desde la gestión de cuenta, el selector público de especialidad, la inscripción y los cobros siguen pendientes.

### Migraciones existentes

Se conserva íntegra la migración original de courses. Nuevas migraciones:

- [Crear categories](../backend/database/migrations/2026_11_15_000001_create_categories_table.php).
- [Ampliar courses](../backend/database/migrations/2026_11_15_000002_add_details_to_courses_table.php).
- [Renombrar categoría como especialidad](../backend/database/migrations/2026_11_15_000003_rename_categories_to_specialties.php).
- [Relacionar Coaches con especialidades](../backend/database/migrations/2026_11_15_000004_create_coach_specialty_table.php).
- [Relacionar cursos con Coaches adicionales](../backend/database/migrations/2026_11_17_000001_create_course_coach_table.php).
- [Añadir portada opcional](../backend/database/migrations/2026_11_18_000001_add_cover_path_to_courses_table.php).
- [Añadir banner opcional](../backend/database/migrations/2026_11_27_000001_add_banner_path_to_courses_table.php).
- [Crear temas y unidades](../backend/database/migrations/2026_11_28_000001_create_course_outline_tables.php).
- [Añadir nivel opcional](../backend/database/migrations/2026_11_20_000001_add_level_to_courses_table.php).

Las dos primeras migraciones ya aplicadas se conservan sin modificaciones. El renombrado usa operaciones nativas para conservar las FK y el CHECK de precio; PostgreSQL requiere además renombrar explícitamente la restricción de `courses.category_id`. El índice único del nombre conserva su nombre histórico, sin alterar su comportamiento. Las reversiones se prueban únicamente en bases aisladas; revertir la tabla intermedia elimina sus asociaciones y no es un procedimiento para reiniciar desarrollo.

El CHECK de precio está definido en la columna mediante SQL común a PostgreSQL y SQLite. La columna monetaria usa precisión decimal real en PostgreSQL; SQLite tiene afinidad numérica y no reproduce toda su precisión. No se afirma equivalencia total entre motores.

Desde la raíz, con desarrollo arrancado:

```powershell
docker compose --env-file .env -p dawtfg -f compose.yaml -f compose.heidi.yaml exec -T backend composer test
./scripts/Test-Backend.ps1
docker compose --env-file .env -p dawtfg -f compose.yaml -f compose.heidi.yaml exec -T backend composer run format:check
```

Las pruebas de esquema se ejecutan en bases aisladas; no revertir migraciones sobre datos de desarrollo para comprobarlas. El esquema no equivale a un flujo completo de creación de cursos.

### Perfil del usuario

La migración `2026_11_21_000001_add_profile_fields_to_users_table.php` amplía users sin otra tabla: bio text nullable, is_private boolean default false y avatar_path string nullable. Conserva nombre, correo, rol, contraseña y relaciones. Su reversión retira únicamente esos tres campos. Los perfiles existentes quedan públicos sin avatar ni biografía; no se inventan inscripciones o estadísticas.

La migración posterior `2026_11_21_000002_add_level_and_bio_privacy_to_users_table.php` añade level integer default 1 y bio_is_private boolean default false, sin cambiar biografía, privacidad general, avatar o credenciales anteriores. No se reescribe la primera migración ya aplicada. Su reversión retira únicamente esos dos campos.

ProfileResource devuelve id, name, level, avatar_url, is_private, can_edit y bio cuando puede consultarse; bio_is_private solo al propietario. Nombre, avatar y nivel general siempre públicos. Para terceros, bio se omite completamente si is_private=true o bio_is_private=true. Solo el propietario consulta todos sus datos o edita el perfil, con cualquier rol; otro Administrator no tiene excepción en esta API. Cambiar el modo general conserva la preferencia de la sección. avatar_path, bio y bio_is_private quedan ocultos en la serialización genérica del modelo; el recurso aplica expresamente la política. No se amplía la asignación masiva de User.

El nivel general comienza en 1 y solo se consulta desde esta API; no se calculan experiencia o ascensos. Se distingue del nivel de cursos y de los rangos por materia (principiante/avanzado/experto), cuyo mecanismo de obtención y asignación queda pendiente. No se crean tablas vacías de rangos, amistad, logros o inscripciones; cada sección añadirá su ajuste al existir, sometido siempre a la privacidad global.

ProfileUpdateService bloquea el usuario y actualiza exclusivamente los campos autorizados. Avatar opcional JPG/PNG/WebP, 2048 KiB y máximos independientes 1024×1024; archivo con nombre generado en disco local privado, servido públicamente solo por profiles/{user}/avatar, incluso con perfil privado. La URL incluye una versión al reemplazarlo. Se conserva el anterior si falla la base, limpiando el reemplazo; se retira el anterior después del guardado confirmado. Los fallos de limpieza se registran, pudiendo dejar archivos huérfanos; no existe atomicidad distribuida entre base y disco. Sin recorte, redimensionado automático ni dependencias adicionales.

### Borrado de cursos

DELETE courses/{course} está reservado al responsable actual y a Administrator, con sesión y CSRF. El permiso de edición de colaboradores no permite borrar. CourseDeletionService bloquea los usuarios pertinentes por id y después el curso, vuelve a comprobar el rol y responsable actuales y elimina la fila dentro de una transacción. course_coach se limpia mediante su FK cascade; usuarios y especialidades se conservan. No se añade soft delete ni otra migración.

La portada se retira después de confirmar el borrado. Un fallo de base conserva fila, equipo y archivo; un fallo de limpieza posterior se registra y puede dejar un archivo privado huérfano, sin fingir que el curso sigue existiendo. La operación devuelve 204 sin cuerpo; el identificador eliminado no provoca resecuenciación de otros cursos. No se promete atomicidad con el disco o con una transacción externa que envolviera el servicio.

El número mostrado por las interfaces utiliza el id existente, compartido por PublicCourseResource y ManagedCourseResource. can_delete se expone solo en la representación privada y se obtiene de la Policy; no hay que deducirlo del rol guardado en el navegador o del permiso de cambio de responsable. cover_url ya está disponible en ambas representaciones para mostrar miniaturas con un tamaño CSS limitado, conservando los archivos originales.


## Inscripciones y destacados — 23 de noviembre de 2026

`enrollments` relaciona un Student con un curso mediante id, user_id, course_id, featured_order nullable y timestamps. Unicidad (user_id,course_id) impide duplicados. Ambas FK borran la asociación al eliminar su extremo, sin borrar el otro. Índice por course_id permite las operaciones relacionadas con el curso. featured_order solo admite 1–3 o null y es único por usuario cuando no es null: como máximo tres destacados ordenados. La sustitución de una selección limpia primero las posiciones y asigna después las nuevas dentro de una transacción.

User::enrollments y Course::enrollments son 1:N; Enrollment pertenece a usuario y curso; User::enrolledCourses es N:M con datos del pivot. Solo Student puede crear inscripciones, en cursos gratuitos del catálogo público. Cada propietario consulta/retira solo las suyas, también tras un cambio posterior de rol. La inscripción no concede permisos de edición ni acceso a borradores. Despublicar conserva la asociación, devolviendo course=null en la consulta propia; borrar un curso retira la asociación y su destacado. No se añade estado de pago o progreso ficticio.

users.enrollments_is_private es false inicialmente y no se expone en la identidad de sesión. En perfiles públicos permite ocultar los cursos destacados; el modo privado global prevalece, sin perder la preferencia. Hasta tres course_ids propios forman la selección, modificable mediante PATCH del perfil con su detección de cambios/cooldown; la lista completa sigue siendo privada. Todos los perfiles públicos utilizan exclusivamente Course::publiclyVisible para las tarjetas; una selección conservada de un curso despublicado no permite leerlo. Endpoints y errores en API_GUIDE/OpenAPI.


## Medallas asignadas por administración

medals contiene id, name (100), specialty_id obligatorio, image_path nullable y timestamps. La pareja specialty_id/name es única también en SQL; el mismo nombre puede existir en dos juegos. La FK restringe borrar una especialidad con medallas, conservando su significado. No se crea otra entidad categoría/juego. La imagen es opcional y corresponde a la definición, no a la asociación.

medal_user relaciona N:M usuarios y medallas mediante PK compuesta user_id/medal_id y timestamps, con índice por medalla. Cualquier rol puede recibir varias medallas de varias especialidades; no se exige pertenecer a la especialidad porque también reciben estudiantes. FK en cascada eliminan asociaciones al desaparecer cualquiera de los extremos, sin borrar el otro extremo. La API de esta entrega crea definiciones y asigna/retira asociaciones; no incorpora edición/borrado de definiciones ni logros calculados.

users.medals_is_private booleano false representa una sección real. La privacidad global prevalece; el propietario conserva lectura de todas sus medallas y su ajuste. En tarjetas públicas docentes se filtran por specialty_id del curso y se omiten por privacidad sin excepción de rol. Relaciones User::medals(), Medal::users(), Medal::specialty() y Specialty::medals(); carga relacionada en lote en catálogo/inscripciones/destacados. Asignaciones administrativas transaccionales e idempotentes con unicidad SQL, sin consumir guardados del perfil.


## Categorías administrables

specialty_categories agrupa los juegos o materias existentes (specialties), por ejemplo Videojuegos -> Counter Strike 2 y Asignaturas -> Matemáticas. Modelo Category con nombre único de hasta 100 y timestamps; cada especialidad recibe category_id nullable, FK de borrado restringido e índice. La tabla usa un nombre distinto de categories para evitar colisiones con índices/constraints conservados por el renombrado histórico categories -> specialties. No se recuperan ni duplican los antiguos grupos: los ID, docentes, medallas y cursos mantienen sus asociaciones originales.

Categoría 1:N especialidades; especialidad 1:N cursos. El curso obtiene su categoría a través de su especialidad, sin duplicar category_id en courses ni alterar nivel/precio/permisos. Categorías nuevas no clasifican automáticamente especialidades anteriores. Las no clasificadas permanecen en catálogo y opciones sin filtro. Administrator crea categorías y clasifica/reclasifica o deja sin clasificar una especialidad; Coach conserva sus grupos y Student no recibe permisos de gestión.

Migración aditiva con FK inline e índice: SQLite puede retirar category_id sin reconstruir specialties, que está referenciada por cursos; PostgreSQL acepta las mismas sentencias. La reversión elimina clasificación/categorías y conserva especialidades/cursos. Las pruebas históricas retiran/reponen primero esta dependencia al ensayar la estructura antigua. Sin seed, clasificación automática o borrado de definiciones por API en este bloque.

## Primeras lecciones

`lessons` pertenece a un apartado mediante course_unit_id (FK cascade) y conserva author_id nullable (FK users, nullOnDelete). El autor se toma de la sesión, sin autoasignación por el cuerpo; eliminar su cuenta conserva el material. title hasta 150 caracteres, body nullable, body_format plain/markdown, video_url normalizada nullable y position al final, con índice por apartado/posición/ID. El formato predeterminado plain conserva el texto de lecciones anteriores, sin reinterpretar sus asteriscos o almohadillas. Debe existir texto, vídeo o imagen, sin lecciones vacías. No se renumeran IDs ni se rellenan cursos existentes con ejemplos.

Creación serializada mediante bloqueo de actor y curso, con revalidación de docencia y padres. Lectura privada por docencia o inscripción vigente y curso visible, según el aula. Apartados con lecciones no se borran; CourseUnitResource incorpora lessons_count con withCount en el listado. Edición/borrado individual disponibles según autoría/responsabilidad; progreso pendiente.

Migración: [Crear lecciones](../backend/database/migrations/2026_12_02_000001_create_lessons_table.php). Las reversiones se comprueban únicamente en bases aisladas y en orden inverso de dependencias.

`lesson_images` pertenece a lessons con FK cascade y posición única por lección. Guarda path privado, alt obligatorio hasta 180 caracteres y posición; la API ofrece id/alt/url con lectura privada anidada del aula. Hasta tres archivos por alta, JPG/PNG/WebP de 2048 KiB y 4096x2048 como máximos independientes. Sin carga remota desde Markdown o HTML. Fallo de creación revierte filas y limpia archivos; borrado autorizado del curso recoge rutas antes del cascade y limpia después del commit. No hay endpoint genérico de almacenamiento público. Migración aditiva: [Imágenes y formato](../backend/database/migrations/2026_12_02_000002_add_lesson_images_and_body_format.php), con reversión comprobada sin alterar el texto anterior.

## Contenido intercalado de lecciones

content_blocks JSON nullable guarda una secuencia tipada de texto/imagen/vídeo dentro de la lección. Los bloques forman un único documento que se crea de manera atómica y comparte autor/permisos; no tienen consultas, autoría o CRUD independientes que justifiquen otra tabla en esta entrega. Las imágenes sí conservan entidad/FK propia para sus archivos. Se permiten hasta 30 bloques, con 30000 caracteres totales de texto y los límites de imágenes anteriores. Cada referencia image_index se limita a los archivos de la misma alta; no se aceptan rutas, URLs de imagen o IDs ajenos. Los enlaces de vídeo se normalizan mediante VideoLink.

Null distingue las lecciones anteriores, que no se convierten en la migración: LessonResource produce blocks al consultar con texto/formato original, imágenes y vídeo, sin cambiar datos o fechas. Un documento nuevo se guarda en content_blocks y los campos anteriores de texto/vídeo quedan vacíos. La posición dentro del array es su orden, sin renumerar IDs de lecciones. PATCH puede sustituir el documento completo; el editor guiado de bloques sigue pendiente.

Migración aditiva: [Bloques de lección](../backend/database/migrations/2026_12_03_000001_add_content_blocks_to_lessons.php). Revertirla elimina los documentos nuevos de esa columna; las pruebas de reversión comprueban que conserva los campos anteriores. No ejecutar reversiones sobre datos reales para ensayar.

Edición y eliminación no necesitan otra migración: autor/ID/padres se conservan; la autorización actual y autoría se comprueban bajo bloqueo actor -> curso. Al sustituir bloques, referencias image_id solo pueden pertenecer a la lección actual; image_index apunta a subidas nuevas. Se conserva el orden de los archivos retenidos y se añaden los nuevos al final; el orden de lectura sigue siendo el del documento. Imágenes no referenciadas se retiran y limpian tras confirmar; rollback conserva originales y limpia nuevas. Actualizaciones sin cambios no alteran fechas. DELETE recoge paths antes del cascade, ajusta posiciones de hermanos manteniendo IDs y limpia después del commit, registrando fallos sin falsear éxito.
