<?php
// Configuración general
declare(strict_types=1);

// ---------------- Configuración (XAMPP / Laragon por defecto) ----------------
const DB_HOST = '127.0.0.1';
const DB_NAME = 'red_vecinal';
const DB_USER = 'root';
const DB_PASS = '';
const NOMBRE_NODO = 'Help Connection';
const MODO_DEMO = true;   // muestra el aviso de "datos ficticios"
// Calles detalladas (requiere Internet). Deja '' para usar solo el mapa sin conexión.
const URL_CALLES = 'https://tile.openstreetmap.org/{z}/{x}/{y}.png';

const DEPARTAMENTOS = ['Ahuachapán','Cabañas','Chalatenango','Cuscatlán','La Libertad','La Paz','La Unión',
                       'Morazán','San Miguel','San Salvador','San Vicente','Santa Ana','Sonsonate','Usulután'];
