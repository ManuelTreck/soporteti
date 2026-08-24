@echo off
REM ===========================================================================
REM  LECTURA DIARIA DEL TONER - lo llama el Programador de tareas de Windows
REM
REM  Esto es el boton "Actualizar hoy" del panel Toner bajo de la portada, pero
REM  corriendo solo. El trabajo lo hace toner_diario.php, que antes de preguntar
REM  nada revisa si ya hay lectura de hoy: si ya hay, se va al tiro.
REM
REM  Por eso la tarea se programa cada hora en horario de oficina y no una sola
REM  vez: en este computador MySQL se levanta al abrir XAMPP, asi que la primera
REM  corrida en que la base este arriba hace el trabajo y las demas no hacen
REM  nada.
REM
REM  Para probarlo a mano, desde una consola:
REM     C:\xampp\htdocs\soporte\toner_diario.bat
REM
REM  El registro de lo que fue pasando queda en:
REM     C:\xampp\htdocs\soporte\respaldos\toner_diario.log
REM ===========================================================================

"C:\xampp\php\php.exe" "C:\xampp\htdocs\soporte\toner_diario.php" %*
exit /b %ERRORLEVEL%
