// Čelní ozubené kolo s evolventním ozubením
// Zadání: vnější průměr 50 mm, 30 zubů, díra 10 mm
// Parametry nahoře se stanou posuvníky (OpenSCAD Customizer)

teeth = 30;           // počet zubů [10:200]
outer_d = 50;         // vnější (hlavový) průměr [mm]
bore_d = 10;          // díra [mm]
thickness = 8;        // tloušťka kola [mm]
pressure_angle = 20;  // úhel záběru [°], běžně 20
clearance = 0.25;     // patní vůle v násobcích modulu
hub_d = 0;            // náboj: průměr, 0 = bez náboje
hub_h = 0;            // náboj: výška nad kolem
key_w = 0;            // drážka pro pero: šířka, 0 = bez drážky
key_h = 0;            // drážka pro pero: hloubka
// rozlišení kružnic ($fa/$fs) nastavuje dílna před každým skriptem, tady nic

// odvozené rozměry
m  = outer_d / (teeth + 2);        // modul: vnější průměr = m * (z + 2)
rp = m * teeth / 2;                // roztečný poloměr
rb = rp * cos(pressure_angle);     // základní poloměr evolventy
ra = outer_d / 2;                  // hlavový poloměr
rf = rp - (1 + clearance) * m;     // patní poloměr
echo(str("modul = ", m, " mm, roztečný průměr = ", 2*rp, " mm, patní průměr = ", 2*rf, " mm"));

// evolventa: bod na poloměru r má parametr t = sqrt((r/rb)^2 - 1) [rad] a polární úhel t - atan(t)
function t_at(r) = r <= rb ? 0 : sqrt(pow(r / rb, 2) - 1);
function theta_deg(t) = t * 180 / PI - atan(t);
function inv_deg(a) = tan(a) * 180 / PI - a;            // evolventní funkce úhlu záběru
half_tooth = 90 / teeth;                                 // polovina tloušťky zubu na roztečné kružnici [°]
off = half_tooth + inv_deg(pressure_angle);              // natočení boku, aby na roztečné kružnici seděl na ±half_tooth

steps = 14;
t0 = t_at(rf);
ta = t_at(ra);
function flank(side) = [for (i = [0:steps]) let (t = t0 + (ta - t0) * i / steps, r = rb * sqrt(1 + t * t), a = side * (off - theta_deg(t))) [r * cos(a), r * sin(a)]];

module tooth() {
    rr = rf - 0.6;  // kořen zubu kousek pod patní kružnici, ať se spojí s diskem
    l = flank(-1);
    r = flank(1);
    polygon(concat([[rr * cos(-off), rr * sin(-off)]], l, [for (i = [steps:-1:0]) r[i]], [[rr * cos(off), rr * sin(off)]]));
}

module gear2d() {
    union() {
        circle(r = rf);
        for (i = [0:teeth - 1]) rotate(i * 360 / teeth) tooth();
    }
}

difference() {
    union() {
        linear_extrude(thickness) gear2d();
        if (hub_d > 0 && hub_h > 0) cylinder(d = hub_d, h = thickness + hub_h);
    }
    translate([0, 0, -1]) cylinder(d = bore_d, h = thickness + hub_h + 2);
    if (key_w > 0 && key_h > 0) translate([-key_w / 2, bore_d / 2 - 0.5, -1]) cube([key_w, key_h + 0.5, thickness + hub_h + 2]);
}
