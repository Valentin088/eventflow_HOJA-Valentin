import { provideHttpClient } from '@angular/common/http';
import { HttpTestingController, provideHttpClientTesting } from '@angular/common/http/testing';
import { TestBed } from '@angular/core/testing';
import { TicketScanner } from './ticket-scanner';

describe('TicketScanner', () => {
  let http: HttpTestingController;

  beforeEach(async () => {
    localStorage.clear();
    await TestBed.configureTestingModule({
      imports: [TicketScanner],
      providers: [provideHttpClient(), provideHttpClientTesting()],
    }).compileComponents();
    http = TestBed.inject(HttpTestingController);
  });

  afterEach(() => {
    http.verify();
    localStorage.clear();
  });

  it('valide un billet puis signale déjà utilisé en cas de doublon', async () => {
    const fixture = TestBed.createComponent(TicketScanner);
    fixture.detectChanges();

    const component = fixture.componentInstance;
    const validPromise = component.processTicketCode('uuid-valide-1');

    http.expectOne('/api/tickets/scan').flush({
      status: 'valid',
      message: 'Billet valide — accès autorisé.',
      ticketCode: 'uuid-valide-1',
      scannedAt: '2030-01-01T18:00:00+00:00',
      eventTitle: 'Concert',
      participant: 'alice@eventflow.test',
    });
    await validPromise;
    fixture.detectChanges();

    const el = fixture.nativeElement as HTMLElement;
    expect(el.querySelector('.scan-result.valid')?.textContent).toContain('Billet valide');

    const dupPromise = component.processTicketCode('uuid-valide-1');
    http.expectOne('/api/tickets/scan').flush(
      {
        status: 'already_used',
        message: 'Billet déjà utilisé.',
        ticketCode: 'uuid-valide-1',
        scannedAt: '2030-01-01T18:00:00+00:00',
      },
      { status: 409, statusText: 'Conflict' },
    );
    await dupPromise;
    fixture.detectChanges();

    expect(el.querySelector('.scan-result.already_used')?.textContent).toContain(
      'Billet déjà utilisé',
    );
  });

  it('mémorise les scans hors-ligne et les synchronise au retour du réseau', async () => {
    const fixture = TestBed.createComponent(TicketScanner);
    fixture.detectChanges();
    const component = fixture.componentInstance as unknown as {
      isOnline: { set: (v: boolean) => void };
      offlineQueue: () => { ticketCode: string; scannedAt: string }[];
      processTicketCode: (code: string) => Promise<void>;
      syncOfflineQueue: () => Promise<void>;
    };

    component.isOnline.set(false);
    await component.processTicketCode('uuid-offline-1');
    fixture.detectChanges();

    expect(component.offlineQueue().length).toBe(1);
    expect(
      (fixture.nativeElement as HTMLElement).querySelector('.scan-result.queued_offline')
        ?.textContent,
    ).toContain('Hors-ligne');

    component.isOnline.set(true);
    const syncPromise = component.syncOfflineQueue();
    const req = http.expectOne('/api/tickets/scan');
    expect(req.request.body.ticketCode).toBe('uuid-offline-1');
    expect(req.request.body.scannedAt).toBeTruthy();
    req.flush({
      status: 'valid',
      message: 'Billet valide — accès autorisé.',
      ticketCode: 'uuid-offline-1',
      scannedAt: req.request.body.scannedAt,
    });

    await syncPromise;
    fixture.detectChanges();

    expect(component.offlineQueue().length).toBe(0);
  });
});
