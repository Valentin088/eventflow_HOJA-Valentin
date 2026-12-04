import { provideHttpClient } from '@angular/common/http';
import { HttpTestingController, provideHttpClientTesting } from '@angular/common/http/testing';
import { TestBed } from '@angular/core/testing';
import { EventList } from './event-list';

describe('EventList', () => {
  let http: HttpTestingController;

  beforeEach(async () => {
    await TestBed.configureTestingModule({
      imports: [EventList],
      providers: [provideHttpClient(), provideHttpClientTesting()],
    }).compileComponents();
    http = TestBed.inject(HttpTestingController);
  });

  afterEach(() => {
    http.verify();
  });

  it("affiche l'erreur d'inscription sans masquer la liste des événements", async () => {
    const fixture = TestBed.createComponent(EventList);
    fixture.detectChanges();

    http.expectOne('/api/events').flush({
      member: [
        {
          id: 1,
          title: 'Atelier vélo',
          description: null,
          startsAt: '2030-01-01T14:00:00+00:00',
          location: 'Parking IUT',
          capacity: 3,
          placesRestantes: 1,
        },
      ],
      totalItems: 1,
    });
    http.expectOne('/api/registrations').flush({ member: [], totalItems: 0 });
    await fixture.whenStable();
    fixture.detectChanges();

    const button = (fixture.nativeElement as HTMLElement).querySelector(
      'button.register',
    ) as HTMLButtonElement;
    button.click();

    http
      .expectOne('/api/registrations')
      .flush(
        { detail: 'La jauge de cet événement est atteinte. Inscription refusée.' },
        { status: 400, statusText: 'Bad Request' },
      );
    // Sur erreur d'inscription, la liste est rafraîchie pour refléter la jauge réelle
    http.expectOne('/api/events').flush({
      member: [
        {
          id: 1,
          title: 'Atelier vélo',
          description: null,
          startsAt: '2030-01-01T14:00:00+00:00',
          location: 'Parking IUT',
          capacity: 3,
          placesRestantes: 0,
        },
      ],
      totalItems: 1,
    });

    await fixture.whenStable();
    fixture.detectChanges();

    const el = fixture.nativeElement as HTMLElement;
    expect(el.querySelector('[role="alert"]')?.textContent).toContain(
      'La jauge de cet événement est atteinte. Inscription refusée.',
    );
    expect(el.querySelector('.cards')).not.toBeNull();
    expect(el.querySelector('.badge.full')?.textContent).toContain('Complet');
  });
});
