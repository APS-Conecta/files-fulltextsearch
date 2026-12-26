# Búsqueda de contenido en Archivos

Proveedor de búsqueda en archivos para Nextcloud 34: conserva el identificador real del usuario al completar los resultados y se distribuye mediante una publicación firmada.

[![Estado de CI](https://github.com/APS-Conecta/files-fulltextsearch/actions/workflows/release.yml/badge.svg?branch=main)](https://github.com/APS-Conecta/files-fulltextsearch/actions/workflows/release.yml)
[![Última versión](https://img.shields.io/github/v/release/APS-Conecta/files-fulltextsearch)](https://github.com/APS-Conecta/files-fulltextsearch/releases/latest)
[![Licencia AGPL-3.0-or-later](https://img.shields.io/badge/licencia-AGPL--3.0--or--later-blue)](https://github.com/APS-Conecta/files-fulltextsearch/blob/main/LICENSE)

![Resultados de «Búsqueda de texto completo» en la búsqueda de Nextcloud](https://aps-conecta.github.io/documentation/_images/files-fulltextsearch.png)

## Qué hace

- Es el proveedor de archivos (`FilesProvider`) de la aplicación de búsqueda de texto completo de Nextcloud (`fulltextsearch`): entrega a su índice el contenido de los archivos de los usuarios.
- Por defecto extrae el texto de los archivos de texto, PDF y de oficina de menos de 20 MB; las carpetas de equipo se indexan solo si se activan en las configuraciones de administración o con `occ files_fulltextsearch:configure`, y los archivos ZIP no se indexan por defecto: se activan con ese comando, porque las configuraciones de administración no ofrecen esa opción.
- Avisa al índice de los cambios: un archivo creado en una sesión de usuario; un archivo modificado, renombrado o eliminado; y un recurso compartido creado o eliminado.
- Respecto del original, incluye la [corrección nextcloud/files_fulltextsearch#463](https://github.com/nextcloud/files_fulltextsearch/pull/463) de la rama `stable34`, que la versión 34.0.2 del original no trae: al completar los resultados usa el identificador real del usuario, sin escaparlo, así que un usuario cuyo identificador lleva un punto recibe sus archivos en los resultados.
- Respecto del original, cada documento de una carpeta de equipo lleva los grupos de su carpeta, también si se indexó antes de activar las carpetas de equipo, si el archivo se compartió fuera de la carpeta o si la cuenta que lo indexó ya no lo tiene. `occ fulltextsearch:index` actualiza los documentos ya indexados: ejecútalo al actualizar la aplicación, al activar las carpetas de equipo y al cambiar los grupos de una carpeta.
- Respecto del original, se publica como versión firmada, verificable con la clave pública de aplicaciones de la suite (`apps.pub`), mediante el flujo compartido de APS Conecta y no en la tienda de aplicaciones; quita los flujos de CI del original y guarda el script heredado `js/files.js` en `src/legacy-files.js`, que la compilación copia sin cambios.

## Estructura

```text
files-fulltextsearch/
├── .github/        flujos de pruebas (ci.yml), de publicación (release.yml) y de comprobación de las reglas de agentes (aps-agent-rules.yml) y de las esperas (aps-loading-check.yml), y esta página
├── .tx/            configuración de Transifex del original
├── LICENSES/       textos de las licencias que declara REUSE.toml
├── appinfo/        manifiesto de la aplicación (info.xml)
├── changelog.d/    cambios sin publicar, que pasan a CHANGELOG.md con la versión
├── css/            estilos de la aplicación
├── docs/           guías para agentes (agents/), en inglés
├── img/            ícono de la aplicación
├── l10n/           traducciones de la interfaz
├── lib/            servidor en PHP: proveedor, servicios, listeners y comando occ
├── src/            interfaz de administración en Vue y el script heredado
├── templates/      plantillas PHP de las configuraciones
├── tests/          pruebas unitarias del original y de este fork
├── vendor-bin/     PHPUnit para las pruebas
├── AGENTS.md       reglas de trabajo para agentes, en inglés
├── CHANGELOG.md    registro de cambios de este repositorio y del original
├── LICENSE         texto de la licencia AGPL
├── NOVEDADES.md    novedades de cada versión, en español
├── README.md       README del original, sin cambios
├── composer.json   dependencias y scripts de PHP
├── package.json    dependencias y scripts de JavaScript
└── vite.config.ts  configuración de la compilación
```

## Requisitos

- Nextcloud 34: `appinfo/info.xml` admite solo esa versión.
- La aplicación de búsqueda de texto completo (`fulltextsearch`) y una plataforma de búsqueda, como `fulltextsearch_elasticsearch` con Elasticsearch, que es la que instala la suite.
- PHP 8.2, la plataforma que fija `composer.json`.
- Para desarrollar: Node.js 24 y npm 11.3 o posterior (`engines` de `package.json`); la publicación compila con Node.js 24.

## Instalación

**En la suite:** [gestion-aio](https://github.com/APS-Conecta/gestion-aio) instala este proveedor desde su versión firmada, junto con la búsqueda de texto completo de Nextcloud AIO.

**En un Nextcloud 34 existente**, desde la última versión firmada:

```bash
base=https://github.com/APS-Conecta/files-fulltextsearch/releases/latest/download
curl -fsSL -O "$base/files_fulltextsearch.tar.gz" -O "$base/info.xml" -O "$base/SHA256SUMS" -O "$base/SHA256SUMS.minisig"
curl -fsSL -O https://raw.githubusercontent.com/APS-Conecta/gestion-aio/main/aps/provisionador/apps.pub
signify-openbsd -V -p apps.pub -m SHA256SUMS -x SHA256SUMS.minisig
sha256sum -c SHA256SUMS
nc=/var/www/nextcloud    # la carpeta de Nextcloud
sudo tar -xzf files_fulltextsearch.tar.gz -C "$nc/apps"
sudo chown -R www-data:www-data "$nc/apps/files_fulltextsearch"
sudo -u www-data php "$nc/occ" app:enable files_fulltextsearch
```

## Inicio rápido de desarrollo

1. Clonar el repositorio: `git clone https://github.com/APS-Conecta/files-fulltextsearch.git && cd files-fulltextsearch`.
2. Revisar la sintaxis de PHP: `find lib -name '*.php' -print0 | xargs -0 -n 1 php -l`.
3. Instalar las dependencias de JavaScript: `npm ci`.
4. Compilar la interfaz de administración: `npm run build`.
5. Copiar el script heredado a su ruta de ejecución: `install -m 644 src/legacy-files.js js/files.js`.

## Publicación de versiones

1. Fijar la versión nueva, por ejemplo `34.0.4`, en `appinfo/info.xml`: `sed -i 's|<version>[^<]*</version>|<version>34.0.4</version>|' appinfo/info.xml`.
2. Escribir en `NOVEDADES.md` la sección `## 34.0.4 - AAAA-MM-DD` con lo que nota una persona (sin ella, `release.yml` falla), y fusionar el cambio en `main` por pull request.
3. Crear y subir la etiqueta; solo un administrador del repositorio puede crear una etiqueta `v*` (conjunto de reglas «Owner version tags»):

   ```bash
   git tag v34.0.4
   git push origin v34.0.4
   ```

4. Esperar el flujo compartido que llama `.github/workflows/release.yml`: comprueba que la etiqueta sea `v` más la versión de `info.xml`, firma `SHA256SUMS` en el entorno `release` y publica `files_fulltextsearch.tar.gz`, `info.xml`, `SHA256SUMS` y `SHA256SUMS.minisig`.

## Documentación

- [Búsqueda de contenido en Archivos](https://aps-conecta.github.io/documentation/desarrollo/files-fulltextsearch.html): la página del repositorio en el sitio, con su procedencia y su publicación.
- [AIO](https://aps-conecta.github.io/documentation/administracion/aio.html): la instalación de la suite, con la búsqueda en documentos.
- [Archivos](https://aps-conecta.github.io/documentation/usuario/archivos/index.html): el manual de uso de Archivos, con la búsqueda por contenido.
- [Novedades de Búsqueda en archivos](https://aps-conecta.github.io/documentation/proyecto/novedades/files-fulltextsearch.html): los cambios publicados, agrupados por versión.

## Proyecto original

Este repositorio es un fork de Full text search - Files, de Nextcloud: [nextcloud/files_fulltextsearch](https://github.com/nextcloud/files_fulltextsearch). Su [README](https://github.com/nextcloud/files_fulltextsearch/blob/26bd54ddcec5e26b1e5e905d7417910d2a6a0baf/README.md) es el `README.md` de la raíz de este repositorio, sin cambios. Lo que este fork cambia respecto del commit `26bd54d` de la rama `stable34` está en [esta comparación](https://github.com/APS-Conecta/files-fulltextsearch/compare/26bd54ddcec5e26b1e5e905d7417910d2a6a0baf...main).

## Licencia

`AGPL-3.0-or-later`, en [LICENSE](https://github.com/APS-Conecta/files-fulltextsearch/blob/main/LICENSE). Vea el [aviso legal](https://aps-conecta.github.io/documentation/aviso.html).
