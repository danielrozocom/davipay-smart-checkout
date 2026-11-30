# Reglas del proyecto

## Control de versiones (obligatorio)
En **cada serie de cambios** realizada al plugin, **siempre** se debe incrementar la versión (patch, ej. `1.3.67` -> `1.3.68`) en los siguientes archivos para que el auto-updater de WordPress/GitHub detecte la actualización:
- `davipay-smart-checkout.php`: cabecera `Version:` y constante `DAVIPAY_SCS_VERSION`.
- `readme.txt`: campo `Stable tag:`.
