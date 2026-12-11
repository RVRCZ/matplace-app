/** Everything outside the calculator and the tools: account pages, lists of models, delivery. */
import { bootThumbs } from './thumbs';
import { bootPrinterPick } from './printer_pick';
import { bootPickup } from './pickup';
import { bootDesigner } from './designer';
import { bootModelPage } from './model_page';
import { bootMeasure } from './measure';
import { bootMenu } from './menu';
import { bootBar } from './bar';
import { mountActionBars } from './sticky';
import { bootFilamentShop } from './filament_shop';
import { bootIntake } from './intake';
import { bootClipRecorders } from './clip_recorder';
import { bootVideoStudio } from './video_studio';

export function bootSite(): void {
    bootThumbs();
    bootPrinterPick();
    bootPickup();
    bootDesigner();
    bootModelPage();
    bootMeasure();
    bootMenu();
    bootBar();
    mountActionBars();   // the bars fixed to the bottom with the price and the main action (docs/AN.md §18)
    bootFilamentShop();  // admin: the filament card from an e-shop link (docs/AL.md §21)
    bootIntake();        // the home page's router: a photo, a file or words → a tool, a person or the calculator (docs/AN.md §22)
    bootClipRecorders(); // admin: clips recorded in the browser for a print's videos (docs/AL.md §13.9, §13.10)
    bootVideoStudio();   // admin: the video studio's media list, saved as it changes (docs/AL.md §13.10)
    // Maty, the guide of the pet figurine and of its order (docs/AN.md §30): her script comes only to a page that printed her
    if ((window as unknown as { MP_MATY?: { page: string } }).MP_MATY) {
        void Promise.all([import('./maty'), import('./maty_pet'), import('./maty_order')]).then(([m, pet, order]) => m.bootMaty((ui) => (ui.cfg.page === 'pet' ? pet.petDriver(ui) : order.orderDriver(ui))));
    }
}
