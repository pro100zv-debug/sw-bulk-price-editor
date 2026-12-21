# SW Bulk Price Editor

![SW Bulk Price Editor](docs/github-social-1280x640.png)

Plugin de WooCommerce para cambiar precios en masa: filtras productos por categoría y atributos (por ejemplo, color Negro o Blanco y talla M) y cambias el precio normal o rebajado de todos de una vez. Cambia los mismos datos que editarías a mano en cada producto, sin cargar la tienda.

**Documentación completa y descarga:** [sergioweb.es/plugins/sw-bulk-price-editor](https://sergioweb.es/plugins/sw-bulk-price-editor/) · Desarrollado por [SergioWeb](https://sergioweb.es/)

## Funciones

- Filtros: tipo de producto (simples y/o variaciones), categorías (incluye subcategorías), productos concretos (búsqueda por nombre o SKU), cualquier atributo global y estado del producto.
- Dentro de un atributo vale cualquiera de los valores elegidos; entre atributos deben cumplirse todos.
- Opcional: incluir variaciones configuradas como «Cualquier color», «Cualquier talla», etc.
- Acciones: poner precio exacto, subir o bajar un % o un importe, descuento % sobre el precio normal, quitar el precio rebajado.
- Redondeo: número entero o terminado en ,99 / ,95 / ,90.
- Vista previa «antes → después» de todo lo que va a cambiar, y lo que se omite con el motivo (por ejemplo, si el precio rebajado quedaría por encima del normal).
- Proceso por lotes de 25 artículos: funciona con miles de productos sin cortes por tiempo.
- Historial con **Deshacer**: restaura los precios anteriores. Si un precio se cambió después a mano, se deja como está.
- Cambia los precios a través de WooCommerce, así que `_price`, la tabla de búsqueda, los rangos de precio de los productos variables y la caché se actualizan solos.
- No hace nada en la tienda ni al guardar productos: solo actúa cuando pulsas Aplicar.

## Uso

WooCommerce → **SW Bulk Prices** → eliges filtros y acción → **Vista previa** → **Aplicar**.

## Requisitos

WordPress 6.0+, WooCommerce 7.0+, PHP 7.4+. Solo atributos globales (Productos → Atributos); los atributos personalizados de un producto no aparecen en los filtros.

## Para desarrolladores

- Filtro `swbpe_batch_size` — artículos por lote (25 por defecto).
- Acción `swbpe_batch_processed( $run_id, $ids )` — después de cada lote.
- Tablas `{prefix}swbpe_runs` y `{prefix}swbpe_items` (historial). Se borran al eliminar el plugin.

## Pruebas

```
php tests/run.php
php tests/summary.php
php tests/ui-render.php > /tmp/swbpe.html && python3 tests/ui-test.py /tmp/swbpe.html
```

## Traducciones

Textos en inglés por defecto, con español y ruso. Para añadir un texto: envolverlo en `__()` / `esc_html__()` con el dominio `sw-bulk-price-editor`, añadir la traducción en `tools/build_i18n.py` y ejecutar `python3 tools/build_i18n.py .`

## Publicar una versión

Subir `Version:` en `sw-bulk-price-editor.php` (y `SWBPE_VERSION`), escribir `RELEASE_NOTES.md` y hacer push a `main`. GitHub Actions crea la etiqueta, la release y `sw-bulk-price-editor.zip`. Los sitios lo ven en Plugins → «Comprobar si hay actualizaciones».

## Licencia

GPL-2.0-or-later.
