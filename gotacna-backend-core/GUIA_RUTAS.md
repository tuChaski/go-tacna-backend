# Cargar recorridos y simular un micro en local

Esta guía usa el backend Laravel, PostgreSQL y Socket.IO de Go Tacna. El JSON de recorridos es un archivo local: el código puede compartirse sin publicar el conjunto de datos de terceros. Obtén autorización para redistribuirlo antes de subirlo a un repositorio o servicio compartido.

## 1. Arrancar el entorno y comprobar la base de datos

Desde `rutas-en-tiempo-real-infraestructura`:

```bash
sudo docker compose up -d --build --wait
sudo docker compose ps
```

El contenedor del backend prepara las migraciones al arrancar. Si necesitas ejecutarlas manualmente en una instalación ya configurada:

```bash
sudo docker compose exec backend php artisan migrate --force
```

Lista las empresas existentes y anota el ID que recibirá los recorridos:

```bash
sudo docker compose exec backend php artisan tinker --execute 'App\Models\Empresa::query()->get(["id","razon_social"])->each(fn ($e) => print($e->id." ".$e->razon_social.PHP_EOL));'
```

El archivo de rutas no identifica a las empresas de este sistema. Elegir `--empresa=ID` vincula **todas** las rutas del archivo a esa empresa; no inventes un vínculo si no conoces al operador real.

## 2. Importar recorridos

Coloca un archivo autorizado en `gotacna-backend-core/rutas-tacna.json`. Esta es la ruta que Docker comparte con Laravel. El archivo debe ser una lista JSON con `longName` y un viaje en `trips[0].geometry` por ruta. Para usar otro nombre, pasa `--archivo=/var/www/html/tu-archivo.json`, siempre dentro de la carpeta compartida.

Desde `rutas-en-tiempo-real-infraestructura`, sustituye `ID` por la empresa elegida:

```bash
sudo docker compose exec backend php artisan rutas:importar-tacna --empresa=ID
sudo docker compose exec backend php artisan rutas:importar-tacna --empresa=ID --apply
sudo docker compose exec backend php artisan rutas:importar-tacna --empresa=ID
```

La primera ejecución muestra una vista previa; solo `--apply` escribe. La tercera debe indicar `0 por crear`, `0 por actualizar`. El comando valida todo el archivo antes de escribir, omite entradas idénticas repetidas y actualiza rutas de la misma empresa y nombre sin duplicarlas. Un nombre cambiado en el archivo puede crear una ruta nueva: revísalo antes de aplicar.

Comprueba `http://localhost:8001/api/v1/rutas?per_page=50`. Cada ruta importada debe incluir `trazado_ruta.coordinates`. La base de datos local permanece en el volumen PostgreSQL de Docker; subir código a GitHub **no** publica los registros. Para que todos vean los mismos recorridos, ejecuta una importación autorizada en la base del backend compartido, usando sus IDs de empresa y una copia de seguridad previa.

## 3. Preparar un micro de prueba

En la web administrativa local, asigna un micro y un conductor a una de las rutas importadas de la **misma empresa**. Busca el ID de la ruta en la respuesta de `GET /api/v1/rutas`. El script comprueba la asignación y se detiene si no coincide; no cambia micros ni conductores.

## 4. Ver movimiento en la app móvil

Desde `gotacna-backend-core` **en la laptop**, fuera de Docker y sin `sudo`, ejecuta:

```bash
python3 simular_micro.py --ruta-id ID --correo CORREO_DEL_CONDUCTOR --minutos 10
```

Introduce la contraseña cuando se solicite. El script no la imprime ni la guarda. Usa únicamente la API HTTP local `http://127.0.0.1:8001/api/v1`: inicia el recorrido, consulta la geometría de esa ruta, envía una posición cada dos segundos a `POST /conductor/posicion` y finaliza al cumplir el tiempo o recibir `Ctrl+C`. Esas posiciones de prueba sí quedan registradas en la base local. Opciones: `--velocidad 20` (km/h), `--intervalo 2` (segundos), `--minutos 10`.

En el teléfono, abre **Pasajero**, actualiza las líneas y selecciona la misma ruta. El mapa nativo mostrará el micro que avanza. La vista web de Expo no dibuja el mapa nativo. Si el teléfono no alcanza `http://IP_DE_TU_LAPTOP:8001/api/v1/rutas`, sigue la configuración LAN del README móvil.

## 5. Comprobar el código

```bash
python3 -m unittest discover -s tests -p 'test_simular_micro.py' -v
sudo docker compose exec backend php artisan test tests/Feature/ImportarRutasTacnaTest.php --compact
```
