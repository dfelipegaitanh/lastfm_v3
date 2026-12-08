# ¿Cómo funciona la sincronización de Last.fm y por qué es tan rápida?

Cuando probamos el sincronizador desde cero durante **2 minutos**, procesó **106 semanas** con apenas 5 canciones por semana y, al volver a correrlo sin borrar la base de datos, revisó esas 106 semanas en apenas **3 segundos** para continuar exactamente donde iba.

Aquí se explica sin tecnicismos **cómo funciona por dentro** y **qué hace la diferencia en velocidad y estabilidad**.

---

## 1. Dos pilares del diseño

### Pilar A: Buscar y guardar por bloques (como hacer mercado con lista en mano)
En lugar de procesar una canción a la vez haciendo decenas de viajes pequeños:
- Primero revisa qué canciones de la semana **ya conocemos** de semanas anteriores para no volver a preguntar por ellas.
- Solo para las canciones nuevas, pregunta los detalles de **todas al mismo tiempo** en paralelo.
- Luego guarda todo el bloque de la semana en la base de datos de un solo viaje.

### Pilar B: Reglas claras de "no duplicados" y caché determinista
- **Reglas de unicidad:** la base de datos reconoce un álbum por **artista + nombre** y una canción por **artista + álbum + nombre**. Aunque Last.fm cambie o deje vacío el código interno (`mbid`) entre una semana y otra, no se crean duplicados.
- **Caché determinista (`lastfm:*`):** las respuestas exitosas de canciones y semanas pasadas se guardan de forma permanente, mientras que la lista de semanas disponibles siempre se consulta fresca sin escribir ni leer caché.

---

## 2. Las cuatro ventajas clave en velocidad y estabilidad

1. **No preguntar dos veces lo que ya sabemos:**
   Si escuchaste la misma canción en la semana 1 y en la semana 40, el sistema recuerda lo que ya guardó en memoria y en la base de datos y se salta esa consulta por completo.

2. **Pedir datos en paralelo en vez de hacer fila:**
   Cuando aparecen canciones nuevas en una semana, el cliente HTTP pide la información de varias canciones al mismo tiempo en lugar de esperar una por una.

3. **Guardar en bloque y con red de seguridad:**
   Cada semana se guarda completa dentro de una transacción o no se guarda nada: si se interrumpe a mitad de camino, la semana queda limpia y lista para retomarse sin dejar datos incompletos.

4. **Saltarse lo ya sincronizado casi al instante:**
   Al volver a correr el comando sin borrar la base de datos, detecta en una sola consulta qué semanas ya están marcadas como sincronizadas y salta directo a las pendientes.
