# Perfils d'usuari

Especificació del comportament de seguretat en l'edició dels perfils de
professorat i alumnat.

## Regles de negoci

- Només Direcció i Administració poden gestionar rols.
- La protecció dels rols s'aplica sempre al servidor.
- Els controls de rols no es mostren a usuaris sense permisos.
- Una petició no autoritzada conserva el rol existent sense impedir
  l'actualització dels altres camps editables.
- Només Direcció pot llevar la vinculació de substitució d'un professor des del perfil.
- Llevar la vinculació buida `sustituye_a` segons la convenció llegada, sense donar
  de baixa el professor ni modificar dates, horaris o altres assignacions.
- La desvinculació s'aplica en guardar el formulari de perfil, només si Direcció
  marca la casella «Llevar vinculació de substitució».
- El perfil mostra «Substitueix a:» amb el nom i cognoms del professor vinculat.
- La casella de desvinculació només es mostra a Direcció si `sustituye_a` apunta
  a un professor existent; un valor buit o una referència inexistent no el mostra.

## Escenaris

### ✅ Usuari sense permisos no veu els controls de rols

**Given** un usuari autenticat sense rol de Direcció o Administració  
**When** obri un formulari de perfil  
**Then** no veu controls per modificar rols.

### ✅ Una petició manipulada no modifica el rol

**Given** un usuari autenticat sense permisos per gestionar rols  
**When** envia manualment el camp rol en una petició PUT del perfil  
**Then** el backend conserva els rols emmagatzemats.

### ✅ El flux autoritzat conserva la gestió de rols

**Given** un usuari de Direcció o Administració  
**When** modifica els rols d'un usuari mitjançant el flux de gestió autoritzat  
**Then** els rols nous es guarden correctament.

### ✅ Professorat i alumnat poden actualitzar la resta del perfil

**Given** un professor o un alumne autenticat sense permisos per gestionar rols  
**When** actualitza les dades ordinàries del seu perfil i manipula el camp rol  
**Then** es guarden les dades ordinàries i es conserva el rol anterior.

### ✅ Secretaria pot tancar la seua sessió sense accés general a Professorat

**Given** una persona autenticada amb únicament el rol Secretaria

**When** utilitza l'opció de tancar sessió del personal

**Then** es tanca la sessió del guard de professorat i es revoca el token web actual

**And** la ruta conserva el nom i l'URL existents i requerix autenticació del guard de professorat

**But** no requerix el rol `profesor` ni concedix accés a les altres rutes de Professorat

**And** el logout d'alumnat continua funcionant pel seu flux separat.

### ✅ Direcció lleva una vinculació de substitució en guardar el formulari

**Given** una persona de Direcció que edita el perfil d'un professor substitut

**When** marca «Llevar vinculació de substitució» i prem «Guardar»

**Then** es buida la vinculació amb el professor substituït i es guarden els altres camps editables del formulari

**And** es conserva l'estat actiu, les dates de baixa i les assignacions del professor

**And** s'utilitza el flux ordinari de desament del perfil, sense petició AJAX separada.

### ✅ Guardar sense marcar la casella conserva la vinculació

**Given** una persona de Direcció que edita el perfil d'un professor substitut

**When** guarda sense marcar la casella de desvinculació

**Then** es conserva la vinculació i es guarden els altres canvis del perfil.

### ✅ La desvinculació està reservada a Direcció

**Given** una persona sense rol de Direcció, inclosa Administració sense este rol

**When** consulta el perfil o envia manualment el camp de desvinculació en guardar

**Then** no veu la casella i el servidor conserva la vinculació

**And** Administració pot guardar els altres camps segons els permisos d'edició existents.

### ✅ La casella només apareix per a professorat amb vinculació

**Given** una persona de Direcció

**When** edita un perfil d'alumnat o d'un professor sense vinculació de substitució, incloses les referències a professorat inexistent

**Then** no es mostra la casella de desvinculació.

**But** si el professor vinculat existix, es mostra «Substitueix a:» amb el seu nom i cognoms i la casella dins del formulari que envia «Guardar».

### ✅ Una validació fallida no lleva la vinculació

**Given** una persona de Direcció que marca la casella de desvinculació

**When** guarda el formulari amb dades que no superen la validació

**Then** es mostra l'error de validació i es conserva la vinculació emmagatzemada.
