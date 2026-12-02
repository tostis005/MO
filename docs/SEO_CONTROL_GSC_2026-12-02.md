# Control SEO — 2 diciembre 2026

Alcance autorizado: máximo 10 URLs, sin cambios globales, sin modificación de URLs, hreflang, canonicals, indexación, Falang, publicidad o plantillas. Fuente: exportación GSC 31-08 a 30-11 de 2026 (tablas agregadas; no cruce consulta×URL).

| URL (ruta) | Clics | Impresiones | CTR | Posición |
|---|---:|---:|---:|---:|
| /tomahawk-que-corte-es-como-cocinarlo-casa/ | 35 | 38247 | 0,09% | 4,41 |
| /en/how-much-protein-in-beef/ | 133 | 149436 | 0,09% | 6,92 |
| /en/olive-oil-calories-tablespoon-100g/ | 10 | 25017 | 0,04% | 7,67 |
| /sobrasada-iberica-que-es-como-se-elabora-que-mirar-al-comprarla/ | 38 | 21569 | 0,18% | 7,75 |
| /cuantos-sobres-salen-jamon-iberico-rendimiento-real-pieza/ | 144 | 20392 | 0,71% | 6,99 |
| /como-empezar-jamon-pezuna-arriba-o-abajo/ | 98 | 24419 | 0,40% | 6,99 |
| /tipos-lentejas-pardina-castellana-beluga-roja-diferencias/ | 187 | 21787 | 0,86% | 5,69 |
| /por-que-aceite-hace-espuma-al-freir-causas-cuando-preocuparse/ | 100 | 43658 | 0,23% | 6,76 |
| /categoria-producto/aceites/ | 28 | 1526 | 1,83% | 6,95 |
| Categoría comercial jamones y paletas | pendiente de confirmar ruta | | | |

## Lista de trabajo

- [ ] Revisar y optimizar 4 artículos con bajo CTR: conservar Tomahawk y sobrasada. Auditoría EN confirma ausencia de onzas en proteína y descripción incompleta de aceite; dos correcciones preparadas, publicación pendiente de verificar.
- [x] Revisar enlaces comerciales de 4 artículos: tres guías con enlaces contextuales publicados y comprobados en producción; espuma del aceite ya muestra referencias 26/27 y se conserva.
- [x] Revisar categorías jamones y aceites: /categoria-producto/jamones-paletas/ tiene filtros, nueve enlaces comerciales y 23 productos visibles en muestra; /categoria-producto/aceites/ presenta campaña 26/27 y sus tres formatos. Conservar las dos categorías.
- [x] Comprobar optimizaciones anteriores: revisado historial GitHub, baseline del 25/10 y HTML de las diez rutas acordadas y una guía de control. No atribuir crecimiento a los cambios sin comparación de ventanas equivalentes.
- [ ] Verificar títulos, H1, enlaces y renderizado en producción.
- [x] Preservar contenidos anteriores: no se ha editado post_content ni metadatos almacenados; módulo MU independiente, retirarlo revierte la intervención. Baseline HTML de título, description, canonical y H1 comprobada antes/después.
- [x] Documentar planificación y estadísticas iniciales en GitHub. Actualizar el estado tras verificar cada intervención.

Tres guías con enlaces comerciales publicadas y verificadas; segunda intervención EN en validación. Comparar ventanas equivalentes de 28 días en enero; no inferir causalidad de exportaciones acumuladas.

## Iteración 2 — confirmación de producción

- GitHub Actions [46838522914](https://github.com/tostis005/MO/actions/runs/46838522914), job 143312864434: success, DEC02_EDITORIAL_DEPLOY_VERIFIED. Antes y después: 3 rutas objetivo y guía de garbanzos de control (sin módulo); metadatos y H1 idénticos, un único módulo en cada objetivo. El plugin solo añade enlaces a productos publicados, visibles, con stock y no repetidos en el contenido.
- Tomahawk y aceite EN revisados en HTML público: respuesta inicial y tablas presentes. Sobrasada conserva contenido y enlaces existentes. Proteína EN: el acceso web al artículo no ha funcionado; pendiente auditoría desde CI, no editar a ciegas.
- Aceites muestra actualmente tres referencias de cosecha 26/27 de 1957; jamones y paletas incluye filtros y enlaces por tipo/formato. Sin cambios en categorías.
- Auditoría HTML de las tres guías y control terminada; pendiente revisar las demás URLs y comprobación visual real móvil/escritorio. No se ha demostrado un incremento de tráfico por este despliegue.


## Iteración 3 — auditoría de producción

- [46841515831](https://github.com/tostis005/MO/actions/runs/46841515831) success: 22/22 respuestas HTML (10 rutas + control × móvil/escritorio). HTTP 200, H1 único, title, description, canonical autorreferente, sin noindex; tres módulos de enlaces en las rutas previstas. No es comprobación visual en navegador real.
- Proteína EN: tabla y datos originales 20–21 g/100 g crudo; sin unidades oz. Preparado párrafo de equivalencias 3 oz y 4 oz basado en valores ya presentes, sin cambiar título ni tabla.
- Aceite EN: metadescripción publicada termina en 'and why'; corrección exacta, manteniendo cantidades existentes. Sin modificación de cuerpo ni título. Módulo nuevo independiente, alcance dos rutas, prueba local y validación antes/después con reversión automática. Código y workflow versionados; pendiente verificar ejecución.
