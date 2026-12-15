<?php
/*
   La revisión de las contraseñas de correo (la incluye usuarios_microsoft.php).
   Solo dice a quién se le cambia la clave: las claves no se muestran.
*/
if (!isset($revisionClaves)) exit;   /* solo se usa desde usuarios_microsoft.php */
$planC = $revisionClaves['plan'];
?>
<form method="POST">
    <input type="hidden" name="accion" value="aplicar_claves">
    <input type="hidden" name="token" value="<?= h($revisionClaves['token']) ?>">

    <section class="caja">
        <div class="caja-cab">
            <div>
                <h2><i class="fas fa-key"></i> Revisa las contraseñas antes de actualizar</h2>
                <span><?= h($revisionClaves['archivo']) ?> · <?= (int)$planC['en_archivo'] ?> correos con clave</span>
            </div>
            <a class="btn claro" href="usuarios_microsoft.php"><i class="fas fa-xmark"></i> Cancelar</a>
        </div>
        <div class="caja-cuerpo">
            <div class="chips">
                <span class="fuerte">Se les cambia la clave <b><?= count($planC['acciones']) ?></b></span>
                <span>Ya tenían la misma <b><?= (int)$planC['iguales'] ?></b></span>
                <?php if ($planC['bloqueadas']): ?><span title="Fichas bloqueadas: no se tocan">Bloqueadas, no se tocan <b><?= (int)$planC['bloqueadas'] ?></b></span><?php endif; ?>
                <?php if ($planC['sin_ficha']): ?><span title="<?= h(implode(', ', $planC['sin_ficha'])) ?>">Correos sin ficha <b><?= count($planC['sin_ficha']) ?></b></span><?php endif; ?>
            </div>
            <p class="nota">Las claves no se muestran acá. Desmarca a quien no quieras cambiarle la clave.</p>
        </div>

        <?php if ($planC['acciones']): ?>
        <div class="tabla-caja">
            <table class="lista">
                <thead><tr>
                    <th class="chk"><input type="checkbox" checked onclick="marcarGrupo('claves', this.checked)" title="Marcar o desmarcar todos"></th>
                    <th>Ficha</th><th>Correo</th><th>En el sistema hoy</th>
                </tr></thead>
                <tbody>
                <?php foreach ($planC['acciones'] as $a): ?>
                    <tr>
                        <td class="chk"><input type="checkbox" name="claves[]" value="<?= h($a['clave']) ?>" data-grupo="claves" checked onchange="contar()"></td>
                        <td><?= h($a['nombre']) ?></td>
                        <td class="mono"><?= h($a['correo']) ?></td>
                        <td><?= $a['tenia'] ? 'Tiene otra clave' : '<span class="igual">Sin clave</span>' ?></td>
                    </tr>
                <?php endforeach; ?>
                </tbody>
            </table>
        </div>
        <?php endif; ?>

        <div class="caja-cuerpo">
            <div class="pie" style="margin:0;position:static;border:0;padding:0;background:none">
                <a class="btn gray" href="usuarios_microsoft.php">Cancelar</a>
                <?php if ($planC['acciones']): ?>
                    <button type="submit" class="btn yellow" id="btnAplicar" onclick="return confirm('¿Cambiar la contraseña de correo en las fichas marcadas?');"><i class="fas fa-check"></i> Aplicar <span id="cuenta">0</span> cambio(s)</button>
                <?php endif; ?>
            </div>
        </div>
    </section>
</form>
