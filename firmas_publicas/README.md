# Publicacion de firmas publicas

Esta es la unica carpeta que se debe subir al hosting publico.

Ruta local:

`C:\xampp\htdocs\soporte\firmas_publicas`

Ruta sugerida en el hosting, como raiz del subdominio `firmas.treck.cl`:

`public_html/firmas/`

URL final esperada ejemplo:

`https://firmas.treck.cl/firma.php?token=xxxxx`

## Que se sube

Subir esta carpeta completa:

```text
firmas_publicas/
  firma.php
  conexion_publica.php
  config.example.php
  schema.sql
  README.md
  api/
    _api.php
    crear_acta.php
    listar_firmadas.php
```

## Que NO se sube

No subir el sistema privado:

```text
usuarios.php
equipos.php
contratos.php
mapa.php
impresoras.php
remotos.php
bodega.php
auth.php
conexion.php
actas_entrega.php
```

## Base de datos publica

En el hosting se debe crear una base nueva, por ejemplo:

`firmas_treck`

Luego, en phpMyAdmin del hosting, seleccionar esa base e importar:

`schema.sql`

Eso crea solo la tabla publica:

`actas_publicas`

No se debe importar la base local completa `soporte`.

## Configuracion en el hosting

En el hosting, copiar:

`config.example.php`

y renombrar la copia como:

`config.php`

Luego editar `config.php` con los datos reales:

```php
define('PUBLIC_DB_HOST', 'localhost');
define('PUBLIC_DB_NAME', 'firmas_treck');
define('PUBLIC_DB_USER', 'usuario_del_hosting');
define('PUBLIC_DB_PASS', 'clave_del_hosting');

define('FIRMAS_API_KEY', 'clave-larga-secreta');
define('FIRMAS_PUBLIC_BASE_URL', 'https://firmas.treck.cl');

define('FIRMAS_MODO_PRUEBA', false);
```

La clave `FIRMAS_API_KEY` debe ser larga y secreta.

## Configuracion en el PC local

En el sistema local debe existir:

`C:\xampp\htdocs\soporte\public_api_config.php`

Con este contenido:

```php
<?php
define('FIRMAS_PUBLIC_API_BASE', 'https://firmas.treck.cl/api');
define('FIRMAS_PUBLIC_BASE_URL', 'https://firmas.treck.cl');
define('FIRMAS_PUBLIC_API_KEY', 'misma-clave-de-FIRMAS_API_KEY');
```

La clave local `FIRMAS_PUBLIC_API_KEY` debe ser igual a la clave publica `FIRMAS_API_KEY`.

## Flujo esperado

1. El sistema local crea el acta en `actas_entrega`.
2. El sistema local envia una copia minima a `api/crear_acta.php`.
3. El colaborador abre `firma.php?token=xxxxx`.
4. El colaborador firma en el dominio publico.
5. El sistema local ejecuta `sincronizar_firmas_publicas.php`.
6. La acta aparece como `Firmada` en el listado local de `actas_entrega.php`.
