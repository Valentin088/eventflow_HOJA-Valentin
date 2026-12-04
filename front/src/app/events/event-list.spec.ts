import { provideHttpClient } from '@angular/common/http';
import { HttpTestingController, provideHttpClientTesting } from '@angular/common/http/testing';
import { TestBed } from '@angular/core/testing';
import { ActivatedRoute, convertToParamMap } from '@angular/router';
import { vi } from 'vitest';
import { EventList } from './event-list';

describe('EventList', () => {
  let http: HttpTestingController;

  function configure(queryParams: Record<string, string> = {}) {
    TestBed.configureTestingModule({
      imports: [EventList],
      providers: [
        provideHttpClient(),
        provideHttpClientTesting(),
        {
          provide: ActivatedRoute,
          useValue: { snapshot: { queryParamMap: convertToParamMap(queryParams) } },
        },
      ],
    });
    http = TestBed.inject(HttpTestingController);
  }

  afterEach(() => {
    http.verify();
  });

  it("affiche l'erreur d'inscription sans masquer la liste des événements", async () => {
    configure();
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
          price: 0,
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
          price: 0,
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

  it('redirige vers Stripe Checkout pour un événement payant', async () => {
    configure();
    const fixture = TestBed.createComponent(EventList);
    const redirectSpy = vi
      .spyOn(
        fixture.componentInstance as unknown as { redirectToUrl: (url: string) => void },
        'redirectToUrl',
      )
      .mockImplementation(() => undefined);

    fixture.detectChanges();

    http.expectOne('/api/events').flush({
      member: [
        {
          id: 2,
          title: 'Concert étudiant',
          description: null,
          startsAt: '2030-02-01T20:00:00+00:00',
          location: 'Amphi A',
          capacity: 100,
          placesRestantes: 50,
          price: 1500,
        },
      ],
      totalItems: 1,
    });
    http.expectOne('/api/registrations').flush({ member: [], totalItems: 0 });
    await fixture.whenStable();
    fixture.detectChanges();

    const el = fixture.nativeElement as HTMLElement;
    expect(el.textContent).toContain('15,00 €');

    (el.querySelector('button.register') as HTMLButtonElement).click();

    http.expectOne('/api/registrations').flush({
      id: 10,
      event: '/api/events/2',
      statut: 'pending',
      registeredAt: '2030-01-01T10:00:00+00:00',
      checkoutUrl: 'https://checkout.stripe.com/c/pay/cs_test_123',
    });

    await fixture.whenStable();
    fixture.detectChanges();

    expect(redirectSpy).toHaveBeenCalledWith('https://checkout.stripe.com/c/pay/cs_test_123');
    expect(el.querySelector('.badge.pending')?.textContent).toContain('Paiement en attente');
  });

  it('affiche un message adapté au retour de paiement Stripe', async () => {
    configure({ payment: 'success' });
    const fixture = TestBed.createComponent(EventList);
    fixture.detectChanges();

    http.expectOne('/api/events').flush({ member: [], totalItems: 0 });
    http.expectOne('/api/registrations').flush({ member: [], totalItems: 0 });
    await fixture.whenStable();
    fixture.detectChanges();

    const status = (fixture.nativeElement as HTMLElement).querySelector('[role="status"]');
    expect(status?.textContent).toContain('Paiement enregistré');
  });

  it('filtre les événements par recherche et par catégorie payant', async () => {
    configure();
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
          placesRestantes: 2,
          price: 0,
        },
        {
          id: 2,
          title: 'Concert étudiant',
          description: null,
          startsAt: '2030-02-01T20:00:00+00:00',
          location: 'Amphi A',
          capacity: 100,
          placesRestantes: 0,
          price: 1500,
        },
      ],
      totalItems: 2,
    });
    http.expectOne('/api/registrations').flush({ member: [], totalItems: 0 });
    await fixture.whenStable();
    fixture.detectChanges();

    const el = fixture.nativeElement as HTMLElement;
    expect(el.querySelectorAll('.card').length).toBe(2);

    const paidButton = Array.from(el.querySelectorAll('.filter-chip')).find((b) =>
      b.textContent?.includes('Payants'),
    ) as HTMLButtonElement;
    paidButton.click();
    fixture.detectChanges();

    let cards = el.querySelectorAll('.card');
    expect(cards.length).toBe(1);
    expect(cards[0].textContent).toContain('Concert étudiant');

    const fullButton = Array.from(el.querySelectorAll('.filter-chip')).find((b) =>
      b.textContent?.includes('Complets'),
    ) as HTMLButtonElement;
    fullButton.click();
    fixture.detectChanges();

    cards = el.querySelectorAll('.card');
    expect(cards.length).toBe(1);
    expect(cards[0].textContent).toContain('Concert étudiant');
  });

  it('télécharge le billet PDF pour une inscription confirmée', async () => {
    configure();
    const fixture = TestBed.createComponent(EventList);
    const downloadSpy = vi
      .spyOn(
        fixture.componentInstance as unknown as {
          triggerBlobDownload: (blob: Blob, filename: string) => void;
        },
        'triggerBlobDownload',
      )
      .mockImplementation(() => undefined);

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
          placesRestantes: 2,
          price: 0,
        },
      ],
      totalItems: 1,
    });
    http.expectOne('/api/registrations').flush({
      member: [
        {
          id: 42,
          event: '/api/events/1',
          statut: 'confirmed',
          registeredAt: '2030-01-01T10:00:00+00:00',
          ticketCode: 'uuid-1234',
        },
      ],
      totalItems: 1,
    });
    await fixture.whenStable();
    fixture.detectChanges();

    const el = fixture.nativeElement as HTMLElement;
    const ticketBtn = el.querySelector('button.btn-ticket') as HTMLButtonElement;
    expect(ticketBtn).not.toBeNull();
    ticketBtn.click();

    const req = http.expectOne('/api/registrations/42/ticket');
    expect(req.request.responseType).toBe('blob');
    req.flush(new Blob(['%PDF-1.4'], { type: 'application/pdf' }));

    await fixture.whenStable();
    expect(downloadSpy).toHaveBeenCalledWith(expect.any(Blob), 'billet-eventflow-42.pdf');
  });
});
