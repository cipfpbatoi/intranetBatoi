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
- La desvinculació és una acció AJAX independent del desament del formulari.
- El perfil mostra «Substitueix a:» amb el nom i cognoms del professor vinculat.
- El control de desvinculació només es mostra a Direcció si `sustituye_a` apunta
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

### ✅ Direcció lleva una vinculació de substitució sense reenviar el formulari

**Given** una persona de Direcció que edita el perfil d'un professor substitut

**When** prem «Llevar vinculació de substitució»

**Then** s'elimina únicament la vinculació amb el professor substituït mitjançant una petició AJAX amb CSRF

**And** es conserva l'estat actiu, les dates de baixa i les assignacions del professor

**And** la pàgina no es recarrega ni s'envien els canvis pendents dels altres camps.

### ✅ La desvinculació està reservada a Direcció

**Given** una persona sense rol de Direcció, inclosa Administració sense este rol

**When** consulta el control del perfil o intenta executar directament la petició

**Then** no veu el botó i el servidor denega l'acció sense alterar la vinculació.

### ✅ El botó només apareix per a professorat amb vinculació

**Given** una persona de Direcció

**When** edita un perfil d'alumnat o d'un professor sense vinculació de substitució, incloses les referències a professorat inexistent

**Then** no es mostra el botó de desvinculació.

**But** si el professor vinculat existix, es mostra «Substitueix a:» amb el seu nom i cognoms i el botó per llevar la vinculació.

### ✅ El botó informa del resultat i permet reintentar un error

**Given** una desvinculació en curs

**When** encara no ha acabat la petició AJAX

**Then** el botó està desactivat per evitar peticions duplicades

**And** si acaba correctament, el nom del professor vinculat i el botó es retiren de la pantalla i es mostra la confirmació

**But** si falla, es mostra un error i el botó torna a estar disponible per reintentar.
