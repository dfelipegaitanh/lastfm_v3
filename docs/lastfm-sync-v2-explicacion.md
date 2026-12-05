# ¿Por qué cambiamos la forma de sincronizar y qué hizo la diferencia en la v2?

Cuando probamos ambos comandos desde cero durante **2 minutos**, la nueva versión (**v2**) procesó **106 semanas** frente a **85 semanas** de la versión original (casi un **25% más rápido** usando apenas 5 canciones por semana), y además evitó un fallo real que detuvo a la versión original más adelante.

Aquí te explico sin tecnicismos **por qué se tomaron esas dos decisiones** y **qué cambió realmente por dentro**.

---

## 1. Los dos cambios clave y por qué se hicieron

### Cambio A: Cambiar la forma en que se busca y se guarda la información (nueva arquitectura)
En la versión original, el proceso funcionaba como ir al supermercado **comprando un producto a la vez**: entraba, buscaba una canción, preguntaba todos sus detalles, iba a la caja a pagarla, salía, y volvía a entrar por la siguiente.

En la **v2**, el proceso funciona como **hacer mercado con lista en mano**:
- Primero revisa qué canciones de la semana **ya conocemos** de semanas anteriores para no volver a preguntar por ellas.
- Solo para las canciones nuevas, pregunta los detalles de **todas al mismo tiempo** en lugar de una por una.
- Luego guarda todo el bloque de la semana en la base de datos de un solo viaje, en vez de hacer decenas de viajes pequeños.

### Cambio B: Poner reglas claras de "no duplicados" en la base de datos y separar la memoria (caché)
- **Reglas de unicidad:** Antes, la base de datos confiaba en que la aplicación no repitiera álbumes ni canciones, pero si Last.fm cambiaba un código interno de una canción entre una semana y otra, la versión original intentaba crearla otra vez como si fuera distinta. Con la nueva regla, la base de datos reconoce una canción por su **artista + álbum + nombre**, evitando duplicados. De hecho, en la prueba real fue justo esa regla la que dejó al descubierto el fallo en la versión original con la canción *Read My Mind*.
- **Caché separada:** Se usó un espacio de memoria completamente aparte para la v2 para que tus datos guardados anteriormente no se mezclen ni se dañen durante las pruebas, y para asegurar que la lista de semanas disponibles siempre se consulte fresca.

---

## 2. ¿Qué fue lo que realmente marcó la diferencia en velocidad y estabilidad?

1. **No preguntar dos veces lo que ya sabemos:**
   Si escuchaste la misma canción en la semana 1 y en la semana 40, la versión original seguía haciendo el mismo trabajo repetido. La v2 recuerda lo que ya guardó en la base de datos y se salta esa consulta por completo.

2. **Pedir datos en paralelo en vez de hacer fila:**
   Cuando aparecen canciones nuevas en una semana, la v2 pide la información de varias canciones al tiempo en vez de esperar a que responda una para pedir la siguiente. Con listas de 5 canciones ya se nota (106 vs 85 semanas), pero con listas de **20 o 50 canciones por semana** la diferencia es muchísimo más grande.

3. **Guardar en bloque y con red de seguridad:**
   En la versión original, si algo fallaba a mitad de una semana, podía quedar información a medias. En la v2, cada semana se guarda completa o no se guarda nada: por eso, cuando detuvimos el comando justo a los 2 minutos, la última semana que estaba a medias quedó limpia y lista para retomarse sin dejar basura.

4. **Saltarse lo ya sincronizado casi al instante:**
   Cuando volvimos a correr la v2 sin borrar la base de datos, tardó apenas **3 segundos** en revisar las 106 semanas que ya estaban listas y continuar con la semana 108.
