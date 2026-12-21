# Esemény-források

Az `/esemeny-gyujtes` skill ezt a listát járja végig: kigyűjti a borhoz köthető
eseményeket, és az újakat átadja az oldalnak. A megbízható honlapokról jövők a szabályok
szerint maguktól kikerülnek, a többi az admin → Jelöltek oldalon vár jóváhagyásra.
Új forrás itt felvéve még NEM megbízható: ahhoz a `public/lib/auto_import.php`
`AUTO_PUBLISH_HOSTS` listájába is be kell írni.

**Csak jövőbeli esemény kell** — minden forrásnál, a lezajlottat meg se nyisd.

Egy sor = egy forrás. A `-` utáni URL a kiindulópont (lista-/programoldal);
megjegyzést a `—` után írhatsz (pl. mire figyeljen az adott oldalon).

## Források

<!-- Ide vedd fel a honlapokat, például:
- https://example.hu/programok — csak a boros programokat nézd
-->
- https://www.boraszportal.hu/bornaptar -  Itt úgy gyűjtsd össze az eseményeket, hogy a részletes oldal megnyitásához rákattintaszt magára az eseményre. Az esemény neve az eseméyn oldal címe legyen. Az időpontot az esemény címe alatt találod, a koordinátákat keresd meg a hely neve alapján és úgy tedd be. A hivatalos weboldalt a 'weboldal'-nál találod, ha van ilyen. A facebook esemény linket a 'facebook esemény' alatt találod, ha van ilyen. Az esemény részletes leírását kérlek a vedd az 'article' html tag alatt megfogalmazott szövegből. A borvidéket válaszd ki a helszín alapján, a címkék kitöltését rád bízom. Ha van olyan információ amely arra utal, hogy ott lehet jegyet venni akkor tedd be kérlek a linket, egyébként jelöld ingyenesnek. Ha nincs kép akkor hagyd üresen, majd később kitöltöm manuálisan.


- https://somloiborbirtok.hu/esemenyek/ - Itt úgy gyűjtsd össze az eseményeket, hogy a részletes oldal megnyitásához rákattintaszt egy esemény bővebben gombjára. Ezután az időpontot szedd ki az 'Időpont:'-hoz köthető részből, a helyszínt a 'Helyszín:'-hez köthető részből, a koordinátákat keresd meg a hely neve alapján és úgy tedd be. A jegyárakat a 'Költség:' részből, ha nincs ott semmi akkor jelöld ingyenesnek az eseményt. A facebook oldalt kérlek a 'Facebook oldal:' részből vedd, a hivatalos honlap az esemény részletes oldala legyen. Az esemény neve és rövid leírása a főcim legyen. A részeltes leírást kérlek az időpont, helyszín, költség, facebook oldal alatti részből vedd ki, a 'Vedd fel velünk a kapcsolatot!' rész már nem kell. Acímke jelölést rád bízom. A borvidéket kérlek a helyszín alapján állítsd be. Ha van a jegyekhez link az oldalon akkor tedd be a jegy-linkhez kérlek. Az esemény részletes oldalán, jobb oldalt találhatóak képek. Onnan az első legyen az esemény képe.
'

- https://www.programturizmus.hu/kategoria-bor-programok.html - Itt úgy gyűjtsd össze az eseményeket, hogy a részletes oldal megnyitásához rákattintaszt magára az eseményre. Arra figyelj kérlek, hogy több oldal is tartalmaz eseményeket, lépkedj végig az összesen. Példa: 1-es oldal: https://www.programturizmus.hu/kategoria-bor-programok.html; 2-es oldal: https://www.programturizmus.hu/kategoria-bor-programok.html?f=10; 3-as oldal: https://www.programturizmus.hu/kategoria-bor-programok.html?f=20. Kérlek addig menj ezen amíg érévnyes URL-t kapsz.  Egy részletes oldalról a következőképp gyűjtsd ki az adatokat: - Esemény neve: A részletes oldalon az esmeény címe amely egy h1 tagben van; - Kezdés és Befejezés: A naptár ikon mellett lévő időpont; - Rövid leírás: Ugyanaz, mint az esemény neve; - Részletes leírás: A naptár és a trékép tű ikon alatti szöveget tedd ide, valamint van egy részletek tab és az ott található információkat is tedd ide, ha az az idei évre vonatkozik; - Helyszín neve és Település: A térkép tű ikon melletti helyszín; - Borvidék: A településhez tartozó borvidék; - Kategória: A kategóriét kérlek a saját tudásod alapján jelöld be a részeltes szöveg alapján; - Hivatalos honlap: A 'Nézze meg a weboldalunkat!' link alatt található weblap címe; - Facebook-esemény: A 'Facebook esemény' link alatt található cím; - Jegy link: A 'Vegye meg jegyét online!' link alatt található weblap címe, ha van. Ha nincs akkor ingyenesnek jelöld az eseményt; -Ár-információ: Ha fizetős az esemény akkor az ár információkat tedd ide; - Kép URL: Ha a leírásban található kép akkor annak a linkjét tedd ide. 

## Facebook-keresések

Mindegyik keresésre ugyanaz érvényes (új kereséshez elég egy új sor):

> Itt úgy gyűjtsd össze az eseményeket, hogy a részletes esemény oldal megnyitásához rákattintaszt magára a facebook eseményre. Egy részletes oldalról a következőképp gyűjtsd ki az adatokat: - Esemény neve: A részletes oldalon magának az eseménynek a címe; - Kezdés és Befejezés: Magának az eseménynek az időpontja; - Rövid leírás: Ugyanaz, mint az esemény neve; - Részletes leírás: Az esemény teljes leírása; - Helyszín neve és Település: Az esemény helyszíne; - Borvidék: A településhez tartozó borvidék; - Kategória: A kategóriét kérlek a saját tudásod alapján jelöld be a részeltes szöveg alapján; - Hivatalos honlap: Magából az eseményből próbáld kérlek kivenni a weblap címét, ha van; - Facebook-esemény: Magának a facebook eseménynek a linkje; - Jegy link: Próbéáld kivenni a facebook eseményből, ha van. Ha nincs akkor ingyenesnek jelöld az eseményt; -Ár-információ: Ha fizetős az esemény akkor az ár információkat tedd ide; - Kép URL: Hagyd üresen (a borítóképhez a szervező engedélye kell); szabad licencű képet keress a skill „Képek" része szerint.

- https://www.facebook.com/search/events/?q=bork%C3%B3stol%C3%B3 — borkóstoló
- https://www.facebook.com/search/events/?q=sz%C3%BCret — szüret
- https://www.facebook.com/search/events/?q=borfesztiv%C3%A1l — borfesztivál
- https://www.facebook.com/search/events/?q=bornapok — bornapok
- https://www.facebook.com/search/events/?q=borvacsora — borvacsora
- https://www.facebook.com/search/events/?q=bort%C3%BAra — bortúra
- https://www.facebook.com/search/events/?q=pincet%C3%BAra — pincetúra
- https://www.facebook.com/search/events/?q=nyitott%20pinc%C3%A9k — nyitott pincék
- https://www.facebook.com/search/events/?q=%C3%BAjbor — újbor
- https://www.facebook.com/search/events/?q=bor%C3%A1szat — borászat
- https://www.facebook.com/search/events/?q=bor — bor
