# Catálogo de paquetes de KALYX

Paquetes `.kxpkg` (cabeceras, pies, barras laterales, páginas y temas) para el **agente de desarrollo** de [KALYX CMS](https://github.com/cyberfred09) (edición completa, 4.0 o posterior). KALYX Community no trae el agente de desarrollo, así que no usa este catálogo.

## Usarlo en tu sitio

1. Añade la dirección del índice en `config/app.php`, dentro de `'ai'`:

   ```php
   'package_catalog' => 'https://raw.githubusercontent.com/cyberfred09/kalyx-packages/main/index.json',
   ```

2. En el panel, **Agente de desarrollo → Catálogo de la comunidad**, pulsa «Cargar el catálogo» y elige «Importar en el taller».

El panel no sale a internet al abrirse: solo cuando pulsas. Un paquete solo se acepta si su huella sha256 y su firma coinciden con las del índice. Nunca se aplica solo: entra en el taller como un proyecto y pasa las mismas comprobaciones que lo que escribe el agente (revisión del diff, código 2FA y copia de seguridad previa). Antes de aplicar, añade a su autor en «Autores de confianza» si confías en él (comprueba su clave por otro canal).

## Publicar un paquete

Solo se admiten paquetes **firmados**.

1. En tu KALYX, **Agente de desarrollo → Firma de los paquetes**: crea la clave del sitio (una vez).
2. Abre un proyecto aplicado y usa «Exportar como paquete» (nombre en minúsculas con guiones, versión `X.Y.Z`).
3. Añádelo al catálogo:

   ```sh
   php tools/catalogo.php add ruta/al/paquete.kxpkg   # lo copia a packages/<nombre>/ y lo añade a index.json
   php tools/catalogo.php check                       # comprueba todo el catálogo
   ```

4. Sube el cambio (commit o pull request). La comprobación automática rechaza el cambio si una huella, una firma o una dirección no coinciden.

### Desde el navegador (sin terminal)

1. En GitHub, **Add file → Upload files** y sube el `.kxpkg` tal cual, a la carpeta `packages/` o a una rama nueva.
2. Desde una copia del repositorio, mueve el archivo a su sitio y regístralo:

   ```sh
   git pull
   mv packages/paquete-1.0.0.kxpkg /tmp/ && git rm -q --cached packages/paquete-1.0.0.kxpkg
   php tools/catalogo.php add /tmp/paquete-1.0.0.kxpkg
   php tools/catalogo.php check
   git add -A index.json packages/ && git commit -m "feat: paquete paquete 1.0.0" && git push
   ```

Mientras el archivo esté suelto en `packages/`, la comprobación automática sale en rojo y ningún sitio lo ve: solo cuenta lo que está en `index.json`.

Para publicar una versión nueva, expórtala con otra versión: una versión publicada no se sustituye.

## Formato

`index.json` (formato `kalyx_catalog` 1):

```json
{
    "kalyx_catalog": 1,
    "packages": [
        {
            "name": "pie-horario", "title": "Pie con horario", "version": "1.0.0",
            "description": "…", "author": "…",
            "url": "https://raw.githubusercontent.com/cyberfred09/kalyx-packages/main/packages/pie-horario/pie-horario-1.0.0.kxpkg",
            "sha256": "<sha256 del .kxpkg>", "public_key": "<clave pública Ed25519 del firmante, 64 hex>"
        }
    ]
}
```

Los paquetes se sirven desde este mismo repositorio (`raw.githubusercontent.com`): KALYX solo los descarga del mismo host que el índice, por HTTPS y sin redirecciones.

Cada paquete es obra de su autor, que indica en él su autoría.
