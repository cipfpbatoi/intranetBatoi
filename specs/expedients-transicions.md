# Transicions protegides d'expedients

Abast aprovat: punts 1 i 2 de la correcció de reenviaments, 04/12/2026.

## Escenaris

1. Donat un part en estat 0, quan el professor l'envia, passa a 1.
2. Donat un part en estat 1, 2, 3, 4 o 5, quan s'intenta reenviar, no canvia cap dada i es mostra un avís.
3. Donat un pendent en estat 1, quan Direcció autoritza, passa a 2; amb qualsevol altre estat es rebutja l'acció.
4. Donat un autoritzat en estat 2, quan Direcció desfà l'autorització, passa a 1; amb qualsevol altre estat es rebutja l'acció.
5. Donat un pendent en estat 1, quan Direcció rebutja, passa a 0; amb qualsevol altre estat es rebutja l'acció.
6. Donat un lot d'impressió, només s'inclouen expedients que continuen en estat 2; es bloquegen durant la generació i el canvi a 3.
7. Donada una pantalla desactualitzada o una petició repetida, es comprova l'estat actual sota bloqueig de fila i no es retrocedeix cap expedient resolt.

## Invariants

- Comprovar l'estat i modificar-lo dins de la mateixa transacció.
- Conservar el flux inicial d'orientació (0 -> 4).
- Mantindre els permisos, les notificacions i les rutes existents.
- No canviar l'estat de registres existents com a part del desplegament.

## Implementació i proves

- `ExpedienteWorkflowService`: origen validat sota bloqueig de fila per a enviament, autorització, devolució i rebuig; revalidació del lot d'autorització.
- `ExpedienteController`: avís quan es rebutja un reenvio.
- `ExpedienteDireccionPanel`: delegació en el flux específic d'expedients.
- `Direccion/Expediente/PrintController`: relectura i bloqueig del lot autoritzat dins de la transacció d'impressió.
- `ExpedienteControllerFeatureTest`: enviament 0 -> 1, rebuig dels estats 1–5, repetició, conservació de dades i permisos.
- `ExpedienteDireccionPanelTest`: matriu d'accions sobre estats 0–5, pantalles desactualitzades, clics repetits, lots obsolets i selecció del PDF.
- Suite `--filter=Expediente`: 52 proves correctes, 189 comprovacions, amb clau d'aplicació temporal de proves.
- Les proves SQLite no acrediten concurrència real de MySQL; la impressió nova es prova fins a la generació del PDF, amb error simulat, i amb lot obsolet buit.

Aprovació: confirmació explícita de l'usuari per als punts 1 i 2.

Status: ready_for_review
