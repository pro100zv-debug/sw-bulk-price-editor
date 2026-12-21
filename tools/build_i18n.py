#!/usr/bin/env python3
"""Builds languages/ (.pot, es_ES and ru_RU .po/.mo) from the PHP sources.

Every string in the code must have a translation in TR, with the same
placeholders, or the script stops with an error.

Run: python3 tools/build_i18n.py .
"""
import os
import re
import struct
import sys

DOMAIN = "sw-bulk-price-editor"
LANGS = ("es_ES", "ru_RU")

TR = {
    "Bulk change WooCommerce prices by category and attributes: exact price, percentage or amount, with preview and undo.": (
        "Cambia precios de WooCommerce en masa por categoría y atributos: precio exacto, porcentaje o importe, con vista previa y deshacer.",
        "Массовое изменение цен WooCommerce по категориям и атрибутам: точная цена, процент или сумма, с предпросмотром и отменой.",
    ),
    "%d left as is": ("%d sin cambiar", "%d оставлено как есть"),
    "1. Which products": ("1. Qué productos", "1. Какие товары"),
    "2. What to change": ("2. Qué cambiar", "2. Что изменить"),
    "Action": ("Acción", "Действие"),
    "All categories": ("Todas las categorías", "Все категории"),
    "Any value": ("Cualquier valor", "Любое значение"),
    "Apply": ("Aplicar", "Применить"),
    "Categories": ("Categorías", "Категории"),
    "Change": ("Cambio", "Изменение"),
    "Change prices of %d items? You can undo it later in History.": (
        "¿Cambiar el precio de %d artículos? Podrás deshacerlo después en Historial.",
        "Изменить цены у %d позиций? Отменить можно потом в Истории.",
    ),
    "Changed": ("Cambiados", "Изменено"),
    "Changing prices: %1$d of %2$d": ("Cambiando precios: %1$d de %2$d", "Меняем цены: %1$d из %2$d"),
    "Connection problem. Click Continue in History to resume.": (
        "Problema de conexión. Pulsa Continuar en Historial para reanudar.",
        "Проблема со связью. Нажмите «Продолжить» в Истории, чтобы возобновить.",
    ),
    "Continue": ("Continuar", "Продолжить"),
    "Date": ("Fecha", "Дата"),
    "Decrease by %": ("Bajar un %", "Уменьшить на %"),
    "Decrease by amount": ("Bajar un importe", "Уменьшить на сумму"),
    "Discount % from regular price": ("Descuento % sobre el precio normal", "Скидка % от обычной цены"),
    "Done": ("Hecho", "Готово"),
    "Done. Changed: %1$d, skipped: %2$d.": ("Hecho. Cambiados: %1$d, omitidos: %2$d.", "Готово. Изменено: %1$d, пропущено: %2$d."),
    "Done. Restored: %1$d, left as is (changed again later): %2$d.": (
        "Hecho. Restaurados: %1$d, sin cambiar (modificados después): %2$d.",
        "Готово. Восстановлено: %1$d, оставлено как есть (их меняли позже): %2$d.",
    ),
    "Draft": ("Borrador", "Черновик"),
    "Ending in .90": ("Terminado en ,90", "С окончанием ,90"),
    "Ending in .95": ("Terminado en ,95", "С окончанием ,95"),
    "Ending in .99": ("Terminado en ,99", "С окончанием ,99"),
    "Enter a value.": ("Introduce un valor.", "Введите значение."),
    "Error:": ("Error:", "Ошибка:"),
    "Filters changed. Click Preview again.": (
        "Los filtros han cambiado. Pulsa Vista previa otra vez.",
        "Фильтры изменились. Нажмите «Предпросмотр» ещё раз.",
    ),
    "Found: %1$d · Will change: %2$d": ("Encontrados: %1$d · Se cambiarán: %2$d", "Найдено: %1$d · Изменится: %2$d"),
    "History": ("Historial", "История"),
    'Include variations set to "Any" value of a selected attribute': (
        "Incluir variaciones con «Cualquier» valor en un atributo seleccionado",
        "Включать вариации с «Любым» значением выбранного атрибута",
    ),
    "Increase by %": ("Subir un %", "Увеличить на %"),
    "Increase by amount": ("Subir un importe", "Увеличить на сумму"),
    "Interrupted": ("Interrumpido", "Прервано"),
    "New price would be zero or less": ("El nuevo precio sería cero o menos", "Новая цена получится нулевой или меньше"),
    "No changes yet.": ("Todavía no hay cambios.", "Изменений пока нет."),
    "No regular price": ("Sin precio normal", "Нет обычной цены"),
    "No rounding": ("Sin redondeo", "Без округления"),
    "No sale price": ("Sin precio rebajado", "Нет цены распродажи"),
    "Not allowed.": ("No permitido.", "Недостаточно прав."),
    "Nothing matches these filters.": ("Nada coincide con estos filtros.", "Под эти фильтры ничего не подходит."),
    "Open": ("Abrir", "Открыть"),
    "Options": ("Opciones", "Параметры"),
    "Pending review": ("Pendiente de revisión", "На утверждении"),
    "Preview": ("Vista previa", "Предпросмотр"),
    "Price": ("Precio", "Цена"),
    "Price stays the same": ("El precio no cambia", "Цена не меняется"),
    "Private": ("Privado", "Личный"),
    "Product": ("Producto", "Товар"),
    "Products": ("Productos", "Товары"),
    "All products": ("Todos los productos", "Все товары"),
    "Search by name or SKU. A variable product includes all its variations.": (
        "Busque por nombre o SKU. Un producto variable incluye todas sus variaciones.",
        "Поиск по названию или артикулу. Вариативный товар включает все свои вариации.",
    ),
    "Product status": ("Estado del producto", "Статус товара"),
    "Product types": ("Tipos de producto", "Типы товаров"),
    "Published": ("Publicado", "Опубликован"),
    "Regular price": ("Precio normal", "Обычная цена"),
    "Remove sale price": ("Quitar precio rebajado", "Убрать цену распродажи"),
    "Restore the old prices of this change?": ("¿Restaurar los precios anteriores de este cambio?", "Вернуть старые цены этого изменения?"),
    "Restoring prices: %1$d of %2$d": ("Restaurando precios: %1$d de %2$d", "Возвращаем цены: %1$d из %2$d"),
    "Rounding": ("Redondeo", "Округление"),
    "Sale price": ("Precio rebajado", "Цена распродажи"),
    "Sale price would not be lower than regular price": (
        "El precio rebajado no sería menor que el normal",
        "Цена распродажи получится не ниже обычной",
    ),
    "Searching…": ("Buscando…", "Ищем…"),
    "Select at least one product status.": ("Selecciona al menos un estado de producto.", "Выберите хотя бы один статус товара."),
    "Select at least one product type.": ("Selecciona al menos un tipo de producto.", "Выберите хотя бы один тип товара."),
    "Set exact price": ("Poner precio exacto", "Задать точную цену"),
    "Showing the first %d rows.": ("Se muestran las primeras %d filas.", "Показаны первые %d строк."),
    "Simple products": ("Productos simples", "Простые товары"),
    "Skipped — %1$s: %2$d": ("Omitidos — %1$s: %2$d", "Пропущено — %1$s: %2$d"),
    "Status": ("Estado", "Статус"),
    "Subcategories are included.": ("Se incluyen las subcategorías.", "Подкатегории включаются."),
    "The percentage must be less than 100.": ("El porcentaje debe ser menor que 100.", "Процент должен быть меньше 100."),
    "The value cannot be negative.": ("El valor no puede ser negativo.", "Значение не может быть отрицательным."),
    "Undo": ("Deshacer", "Отменить"),
    "Undo interrupted": ("Deshacer interrumpido", "Отмена прервана"),
    "Undone": ("Deshecho", "Отменено"),
    "Value": ("Valor", "Значение"),
    "Variations of variable products": ("Variaciones de productos variables", "Вариации вариативных товаров"),
    "Whole number": ("Número entero", "Целое число"),
    "Will change": ("Se cambiará", "Изменится"),
    "Within one attribute any selected value matches; between attributes all must match.": (
        "Dentro de un atributo vale cualquiera de los valores elegidos; entre atributos deben cumplirse todos.",
        "Внутри одного атрибута подходит любое выбранное значение; между атрибутами должны совпасть все.",
    ),
    "−%s%% from regular price": ("−%s%% sobre el precio normal", "−%s%% от обычной цены"),
}

CALL_RE = re.compile(
    r"\b(?:__|esc_html__|esc_html_e|esc_attr_e|esc_attr__)\(\s*'((?:[^'\\]|\\.)*)'\s*,\s*'" + DOMAIN + r"'"
)
HEADER_RE = re.compile(r"^\s*\*\s*Description:\s*(.+?)\s*$", re.M)
PH_RE = re.compile(r"%(?:\d+\$)?[sd]|%%")


def extract(root):
    found = {}
    for base, dirs, files in os.walk(root):
        dirs[:] = [d for d in dirs if d not in ("plugin-update-checker", "tests", "tools", ".git", ".github")]
        for name in files:
            if not name.endswith(".php"):
                continue
            path = os.path.join(base, name)
            text = open(path, encoding="utf-8").read()
            for m in CALL_RE.finditer(text):
                s = m.group(1).replace("\\'", "'").replace("\\\\", "\\")
                found.setdefault(s, os.path.relpath(path, root))
            if name == DOMAIN + ".php":
                h = HEADER_RE.search(text)
                if h:
                    found.setdefault(h.group(1), name)
    return found


def po_escape(s):
    return s.replace("\\", "\\\\").replace('"', '\\"').replace("\n", "\\n")


def write_po(path, strings, lang, idx):
    head = [
        'msgid ""',
        'msgstr ""',
        '"Content-Type: text/plain; charset=UTF-8\\n"',
        '"Content-Transfer-Encoding: 8bit\\n"',
        '"Project-Id-Version: SW Bulk Price Editor\\n"',
    ]
    if lang:
        head.append('"Language: %s\\n"' % lang)
    out = ["\n".join(head), ""]
    for s, src in sorted(strings.items()):
        tr = TR[s][idx] if lang else ""
        out.append("#: %s\nmsgid \"%s\"\nmsgstr \"%s\"\n" % (src, po_escape(s), po_escape(tr)))
    open(path, "w", encoding="utf-8").write("\n".join(out))


def write_mo(path, pairs):
    pairs = sorted(pairs.items())
    ids = b""
    strs = b""
    offsets = []
    for k, v in pairs:
        kb, vb = k.encode("utf-8"), v.encode("utf-8")
        offsets.append((len(ids), len(kb), len(strs), len(vb)))
        ids += kb + b"\0"
        strs += vb + b"\0"
    n = len(pairs)
    keystart = 7 * 4 + 16 * n
    valuestart = keystart + len(ids)
    koffsets, voffsets = [], []
    for o1, l1, o2, l2 in offsets:
        koffsets += [l1, o1 + keystart]
        voffsets += [l2, o2 + valuestart]
    data = struct.pack("Iiiiiii", 0x950412DE, 0, n, 7 * 4, 7 * 4 + n * 8, 0, 0)
    data += struct.pack("%di" % len(koffsets), *koffsets)
    data += struct.pack("%di" % len(voffsets), *voffsets)
    data += ids + strs
    open(path, "wb").write(data)


def main():
    root = sys.argv[1] if len(sys.argv) > 1 else "."
    strings = extract(root)
    errors = []
    for s in strings:
        if s not in TR:
            errors.append("Missing translation: " + s)
            continue
        for t in TR[s]:
            if sorted(PH_RE.findall(s)) != sorted(PH_RE.findall(t)):
                errors.append("Placeholders differ: %s → %s" % (s, t))
    if errors:
        print("\n".join(errors))
        sys.exit(1)

    lang_dir = os.path.join(root, "languages")
    os.makedirs(lang_dir, exist_ok=True)
    write_po(os.path.join(lang_dir, DOMAIN + ".pot"), strings, None, 0)
    for idx, lang in enumerate(LANGS):
        write_po(os.path.join(lang_dir, "%s-%s.po" % (DOMAIN, lang)), strings, lang, idx)
        pairs = {s: TR[s][idx] for s in strings}
        pairs[""] = "Content-Type: text/plain; charset=UTF-8\nLanguage: %s\n" % lang
        write_mo(os.path.join(lang_dir, "%s-%s.mo" % (DOMAIN, lang)), pairs)
    unused = sorted(set(TR) - set(strings))
    print("Strings: %d, languages: %s" % (len(strings), ", ".join(LANGS)))
    if unused:
        print("Unused translations: " + "; ".join(unused))


if __name__ == "__main__":
    main()
