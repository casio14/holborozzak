<?php
// Kiemelt-stílusú felhívások, amikor épp nincs kiemelt esemény (index.php, esemenyek.php).
// Nem események: nem kerülnek a JSON-LD-be és az impresszió-mérésbe sem.
?>
        <article class="event-card promo-card">
          <a class="event-card__media promo-card__media" href="esemeny-bekuldes" tabindex="-1" aria-hidden="true">
            <span class="promo-sheet">
              <span class="promo-sheet__mon">Hamarosan</span>
              <span class="promo-sheet__day">?</span>
            </span>
            <span class="promo-card__shout">Itt lehetne a&nbsp;te borrendezvényed</span>
            <span class="event-card__badge">Szervezőknek</span>
          </a>
          <div class="event-card__body">
            <p class="event-card__date">Bármikor, bárhol az országban</p>
            <h3 class="event-card__title"><a href="esemeny-bekuldes">Küldd be a borrendezvényed!</a></h3>
            <p class="promo-card__text">Fesztivál, kóstoló, pincetúra vagy borvacsora: add meg az adatait, és jóváhagyás után felkerül a listára, a naptárba és a térképre.</p>
            <div class="promo-card__foot">
              <a class="btn btn--primary" href="esemeny-bekuldes">Esemény beküldése</a>
              <span class="tag tag--free">Ingyenes</span>
            </div>
          </div>
        </article>
        <article class="event-card promo-card">
          <a class="event-card__media promo-card__media promo-card__media--gold" href="mailto:info@holborozzak.hu?subject=Esem%C3%A9ny%20kiemel%C3%A9se" tabindex="-1" aria-hidden="true">
            <svg class="promo-medal" viewBox="0 0 24 24" aria-hidden="true">
              <circle cx="12" cy="12" r="11" fill="var(--wine-700)"/>
              <circle cx="12" cy="12" r="9.2" fill="none" stroke="var(--gold)" stroke-width=".5"/>
              <path d="M12 8.6c0-1.6.8-2.6 2.2-3" fill="none" stroke="var(--gold-200)" stroke-width=".8" stroke-linecap="round"/>
              <g fill="var(--gold-200)"><circle cx="9.2" cy="10" r="1.45"/><circle cx="12" cy="10" r="1.45"/><circle cx="14.8" cy="10" r="1.45"/><circle cx="10.6" cy="12.5" r="1.45"/><circle cx="13.4" cy="12.5" r="1.45"/><circle cx="12" cy="15" r="1.45"/></g>
            </svg>
            <span class="promo-card__shout">Legyen a&nbsp;tiéd az&nbsp;első hely</span>
            <span class="event-card__badge">Kiemelés</span>
          </a>
          <div class="event-card__body">
            <p class="event-card__date">Ez a hely most szabad</p>
            <h3 class="event-card__title"><a href="mailto:info@holborozzak.hu?subject=Esem%C3%A9ny%20kiemel%C3%A9se">Emeld ki az eseményed!</a></h3>
            <p class="promo-card__text">A kiemelt esemény itt, a lista tetején jelenik meg nagy képpel, a térképen arany érmet, a naptárban csillagot kap.</p>
            <div class="promo-card__foot">
              <a class="btn btn--gold" href="mailto:info@holborozzak.hu?subject=Esem%C3%A9ny%20kiemel%C3%A9se">Érdekel a kiemelés</a>
            </div>
          </div>
        </article>
