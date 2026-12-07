"""
The variants of the ready-made trophy figures (/tools/trophy, docs/AX.md §11): every sport has several figures to choose from.
Variant 1 is the figure of round 2 (resources/trophy/<key>.stl, scripts/trophy_gallery.py); the variants 2..n are
resources/trophy/<key>_<n>.stl + .png and are made here, by another route than round 2:

    words -> a concept PICTURE of one bronze statuette (Gemini, looked at and thrown away when the pose, the hands or the
    equipment are wrong; it costs next to nothing) -> Tripo image-to-model (40 credits, geometry only, detailed)
    -> the build of round 2 (trophy_gallery.build: one closed body, flat bottom, 60 000 triangles, 100 mm), with the thin parts alone
    made up to 2.5 mm at 80 mm (thin_parts, docs/AX.md §13).

The picture fixes what plain text-to-model leaves to chance: which way the figure looks (the camera of the picture is the
front of the model), a racket head as a solid plate, one hand on the handle, a sturdy sculptural body.

    python scripts/trophy_variants.py concept <name,...|key|all> [--again]   concept pictures (storage/app/trophy_gallery/v_<name>.concept.png)
    python scripts/trophy_variants.py csheet <out.png> <name,...|key>         the concept pictures side by side, to look at
    python scripts/trophy_variants.py model <name,...|key> [--again] [--batch 6]   image-to-model for the concepts, raw GLB v_<name>.glb (at most --batch at once)
    python scripts/trophy_variants.py fetch <name,...>                         the raw GLB of a task already logged (a run that stopped before it ended)
    python scripts/trophy_variants.py review <out.png> <name,...>             raw models from the front and from the side (depth-correct)
    python scripts/trophy_variants.py build <name> [--raw GLB] [--turns 3] [--cut 0.02] [--grow MM | --whole] [--faces 60000] [--out DIR]
        (a figure under 2.5 mm gets sleeves on its thin parts alone, thin_parts below; --whole or --grow MM grow the whole body as round 2 did)
    python scripts/trophy_variants.py join <name>                             a ball left beside the figure as a loose body is moved to touch it and united (then build again)
    python scripts/trophy_variants.py stand [--out DIR]                       how each file stands: footprint, centre of mass, thinnest place
    python scripts/trophy_variants.py closed [--out DIR]                      one JSON object for the test: closed, bodies, triangles, z0, height of every file
    python scripts/trophy_variants.py thumbs [name,...] [--out DIR]           the pictures of the tiles again (the depth-correct renderer)
    python scripts/trophy_variants.py sheets <prefix> [--out DIR]             contact sheets <prefix>1.png ..., all variants of a sport in a row

A name is <key>_<n> (football_2). The keys are read from .env (TRIPO_API_KEY, GEMINI_API_KEY), never printed, never written.
"""
import base64
import io
import json
import os
import sys
import time
import urllib.error
import urllib.request

sys.path.insert(0, os.path.dirname(os.path.abspath(__file__)))
import trophy_gallery as tg  # noqa: E402

WORK = tg.WORK
LOG = os.path.join(WORK, "variants.jsonl")
IMAGE_MODEL = "gemini-2.5-flash-image"

PERSON = (" Stylised sculpture of a fit person fully dressed in the sport's clothes (not a bodybuilder, never bare-chested), sturdy arms and legs, a calm face with simple clear features (eyes, nose, mouth, not a blank mannequin head), satin bronze (not mirror chrome), correct hands with closed fingers. "
          "One solid cast piece, chunky, no thin parts, nothing see-through. Full body from head to feet, the whole figure inside the frame with a margin, "
          "seen from the front (slightly three-quarter) at eye level. NO base, NO plinth, NO stand, no ground plate, no text. "
          "Plain uniform light grey background, soft even studio light.")
THING = (" One solid cast piece, chunky, every part thick, nothing thin, nothing see-through. The whole object inside the frame with a margin, seen from the front at eye level. "
         "It stands on its own round foot; NO box, NO plinth and NO plate under it, no text, no engraving. Plain uniform light grey background, soft even studio light.")
P = "Product photo of a single polished bronze award statuette of "
T = "Product photo of a single polished bronze award trophy topper: "
RACKET = " The racket head is one solid thick oval plate with a raised rim and a shallow engraved string grid, not see-through."
BAT = " The paddle is clearly a table tennis bat: a round thick blade and a short handle in the fist."
BIKE = " both wheels are solid thick discs without spokes, very thick frame tubes, no cables, no chain"
NOHEJ = (" Nohejbal (Czech foot tennis) is played with the feet and the head, never the hands: the hands do not touch the ball. The player wears a sports T-shirt,"
         " shorts and indoor sports shoes without studs. No net, no ground.")

# name -> the words of the concept picture
CONCEPTS = {
    # first figures made again by the picture route (4 Dec 2026, docs/AX.md §13): built with `build <key> --raw v_<key>_1.glb`
    "cyclist_1": "Product photo of a single polished bronze award statuette of a racing cyclist in a helmet and a jersey riding a road bicycle to the right. STRICT SIDE PROFILE VIEW: the camera looks at the bicycle exactly at a right angle from its side, so both wheels are seen as two full circles next to each other and the frame as a flat triangle; the rider is bent low over the handlebars, hands on the bars, feet on the pedals;" + BIKE + ". Stylised sculpture, the rider fully dressed, a calm face with simple clear features, satin bronze (not mirror chrome). One solid cast piece, chunky, no thin parts. The whole statuette inside the frame with a margin, at eye level. NO base, NO plinth, NO stand, no ground plate, no text. Plain uniform light grey background, soft even studio light.",
    "medal_1": T + "a big round winner's medal standing upright on its edge on a small round foot, hanging from a wide thick folded ribbon above it: on the face of the medal a large raised numeral 1 inside a raised laurel wreath, a thick raised rim round the edge; the back of the medal is flat." + THING,
    # football
    "football_2": P + "a woman football (soccer) player with a ponytail dribbling: running pose with one foot flat on the ground, the ball on the ground touching her other foot." + PERSON,
    "football_3": P + "a football (soccer) goalkeeper in gloves standing with feet wide apart and knees bent, holding the ball in both hands in front of the chest." + PERSON,
    "football_4": P + "a football (soccer) player in a loose short-sleeved jersey that hides the chest and belly, shorts and long socks, standing proudly with one foot resting on top of a ball that lies on the ground, hands on the hips." + PERSON,
    "football_5": P + "a football (soccer) player celebrating: standing with feet apart, lifting a winner's cup above the head with both hands, a ball on the ground touching one foot." + PERSON,
    # the ball
    "ball_2": T + "a football (soccer ball) with clearly raised panels and deep seams sitting on top of a short thick fluted column with a wide round foot." + THING,
    "ball_3": T + "the golden boot award: a football boot with studs resting on top of a football (soccer ball) with raised panels, the ball on a short thick neck with a wide round foot; taller than wide." + THING,
    "ball_4": T + "a football (soccer ball) with raised panels cradled in a thick laurel wreath that rises round it from a short thick stem with a wide round foot." + THING,
    "ball_5": T + "a goalkeeper's glove standing upright as an open hand holding a football (soccer ball) in its palm, the cuff of the glove widening into a round foot." + THING,
    # cups
    "cup_2": T + "a tall slim winner's cup: a narrow tall goblet with two long thick handles, a thick stem with a knob and a wide round foot." + THING,
    "cup_3": T + "a classic winner's cup with a lid: a round bowl with two thick handles, a domed lid with a ball finial on top, a thick stem and a wide round foot." + THING,
    "cup_4": T + "a wide shallow bowl cup without handles (a tazza), a thick fluted bowl on a thick short stem with a wide round foot." + THING,
    "cup_5": T + "a winner's cup with two thick handles and a big raised five-pointed star on the front of its bowl, a thick stem and a wide round foot." + THING,
    # stars
    "star_2": T + "a five-pointed star on top of a thick twisting flame-like swoosh that rises from a wide round foot." + THING,
    "star_3": T + "a thick five-pointed star standing inside a thick round laurel wreath, the star's points joined to the wreath, on a short thick neck with a wide round foot." + THING,
    "star_4": T + "three thick five-pointed stars of different sizes in a cluster, overlapping and joined, the biggest in the middle, rising from a short thick column with a wide round foot." + THING,
    "star_5": T + "a shooting star: a thick five-pointed star at the top of a wide thick curved tail of three bands that sweeps up from a wide round foot." + THING,
    # medals and laurels
    "medal_2": T + "a thick laurel wreath, open at the top, two leafy branches tied at the bottom with a bow, standing upright on a short thick neck with a wide round foot." + THING,
    "medal_3": T + "a big round medal standing upright: a thick disc with a raised five-pointed star in the middle and a raised rim, a thick folded ribbon above, on a short thick neck with a wide round foot." + THING,
    "medal_4": T + "a heraldic shield standing upright with a big raised five-pointed star in its middle and a raised rim, two thick laurel branches rising along its two sides and fused to it along their whole length, on a short thick neck with a wide round foot." + THING,
    "medal_5": T + "an award rosette: a thick round pleated rosette with a raised number 1 in its centre and two thick ribbon tails hanging down to a wide round foot they merge into." + THING,
    # ice hockey
    "hockey_2": P + "an ice hockey player in full gear and helmet in the wind-up of a slap shot: knees bent, both skates on the ground, a hockey stick as thick as his wrist held in both gloves, the blade of the stick on the ground next to a puck." + PERSON,
    "hockey_3": P + "a woman ice hockey player in full gear and helmet with a ponytail coming out under the helmet, skating and carrying the puck, a hockey stick as thick as her wrist held low in both gloves with its blade on the ground." + PERSON,
    "hockey_4": P + "an ice hockey player in full gear and helmet celebrating a goal: standing on both skates, one fist raised high, the other hand holding a hockey stick as thick as his wrist upright beside him with its blade on the ground." + PERSON,
    "hockey_5": P + "an ice hockey player in full gear without a helmet standing upright as a champion, both skates on the ground, leaning with both gloves on the top of a hockey stick as thick as his wrist that stands in front of him, blade on the ground." + PERSON,
    # the goalkeeper
    "hockey_goalie_2": P + "an ice hockey goalkeeper in the butterfly save: down on both knees with the big leg pads spread flat on the ground, mask on, catching glove up at the side, blocker holding a thick goalie stick whose wide blade lies on the ground in front." + PERSON,
    "hockey_goalie_3": P + "an ice hockey goalkeeper standing upright in the ready stance, big leg pads together, mask on, the catching glove open and raised beside the shoulder, the blocker holding a thick goalie stick with the wide blade on the ground." + PERSON,
    "hockey_goalie_4": P + "an ice hockey goalkeeper with the mask on his head making a glove save: one knee down on the ground, the other leg pad stretched to the side on the ground, the catching glove stretched out high to the side with a puck in it, a thick goalie stick in the other hand, blade on the ground. The figure alone, nothing under it: no slab, no ice plate." + PERSON,
    "hockey_goalie_5": P + "a woman ice hockey goalkeeper standing relaxed as a winner, big leg pads, the mask pushed up on top of her head so that her face and a braid are seen, a thick goalie stick held upright beside her, the catching glove on her hip." + PERSON,
    # golf
    "golf_2": P + "a woman golfer with a ponytail and a visor at the finish of her swing: standing on both feet, body turned, a golf club as thick as her wrist held in both hands behind her neck, lying across her shoulders." + PERSON,
    "golf_3": P + "a golfer in a flat cap, a polo shirt and long trousers putting: standing with feet apart, bent slightly forward, both hands together holding a short putter as thick as his wrist that reaches straight down to the ground, a golf ball on the ground at the putter's head." + PERSON,
    "golf_4": P + "a golfer in a polo shirt and a cap standing relaxed, one hand resting on the grip end of a golf driver (a slim shaft as thick as a finger with a big club head) that stands with its club head on the ground beside him, the other hand on his hip." + PERSON,
    "golf_5": P + "a golfer in a cap, a polo shirt and long trousers celebrating a putt with a small modest fist pump at chest height, standing on both feet, the other hand holding a golf club as thick as his wrist down along his leg with its head on the ground." + PERSON,
    # minigolf
    "minigolf_2": P + "a woman minigolf player with a ponytail putting: standing with feet apart, bent forward, both hands on a short putter as thick as her wrist that reaches straight down to the ground, a ball on the ground at the putter's head." + PERSON,
    "minigolf_3": P + "an adult man minigolf player of normal proportions in a T-shirt and shorts celebrating a hole in one: standing on both feet, one arm raised with a fist, the other hand holding a short putter as thick as his wrist down along his leg with its head on the ground, a ball at his feet." + PERSON,
    "minigolf_4": P + "a minigolf player in a T-shirt and shorts crouching low on both feet to read the line, one hand holding a short putter as thick as his wrist upright in front of him with its head on the ground, a ball on the ground before him." + PERSON,
    "minigolf_5": P + "a boy minigolf player in a cap standing proudly with feet apart, a minigolf putter (a short straight shaft with a small flat putter head at its end, not a bat) resting on his shoulder held with one hand, the putter head up behind the shoulder, a ball held up in the other hand at chest height." + PERSON,
    # tennis (tennis_2 is the pilot of the route: a woman's two-handed backhand)
    "tennis_2": P + "a woman tennis player hitting a two-handed backhand: feet wide apart and both on the ground, knees bent, ponytail, short skirt, both hands on the handle of a tennis racket held up beside the shoulder." + RACKET + PERSON,
    "tennis_3": P + "a man tennis player hitting a forehand: feet wide apart and both on the ground, knees bent, the right arm stretched out to the side holding a tennis racket by the end of its handle in one hand, the left arm forward for balance." + RACKET + PERSON,
    "tennis_4": P + "a woman tennis player in a visor and a skirt at the start of her serve: both feet on the ground, one arm stretched straight up with a tennis ball on the palm, the other hand holding a tennis racket down beside her leg by its handle." + RACKET + PERSON,
    "tennis_5": P + "a tennis champion celebrating: a man standing on both feet, one arm raised high holding a tennis racket by its handle, the other fist clenched at the chest." + RACKET + PERSON,
    # floorball
    "floorball_2": P + "a woman floorball player with a ponytail, in a jersey, shorts and knee socks, shooting: feet wide apart, knees bent, a floorball stick as thick as her wrist held low in both hands, its curved blade on the ground behind a ball with round holes." + PERSON,
    "floorball_3": P + "a floorball goalkeeper kneeling upright on both knees on the ground, in a padded long-sleeved jersey, long trousers and a helmet with a face cage, no stick, both gloved hands open and spread out to the sides at shoulder height, a ball with round holes on the ground before the knees." + PERSON,
    "floorball_4": P + "a floorball player in a jersey, shorts and knee socks celebrating a goal: standing on both feet, one fist raised high, the other hand holding a floorball stick as thick as his wrist upright beside him with its curved blade on the ground." + PERSON,
    "floorball_5": P + "a floorball player in a jersey, shorts and knee socks standing upright, guarding a ball with round holes on the ground with the curved blade of a floorball stick as thick as his wrist, held in both hands in front of him." + PERSON,
    # basketball
    "basketball_2": P + "a woman basketball player with a ponytail dribbling low: knees bent, feet wide apart and both on the ground, one hand pressing a basketball down at knee height, the ball joined to the hand, the other arm out to guard." + PERSON,
    "basketball_3": P + "a basketball player standing upright with feet apart, holding a basketball against the hip with one arm, the other hand on the other hip, a confident champion pose." + PERSON,
    "basketball_4": P + "a basketball player in a set shot: both feet on the ground on the toes, knees slightly bent, both arms raised above the head with a basketball resting on the hands." + PERSON,
    "basketball_5": P + "a basketball player in a low triple-threat stance: feet wide apart and both on the ground, knees bent, holding a basketball in both hands at the side of the waist, looking ahead." + PERSON,
    # volleyball
    "volleyball_2": P + "a woman volleyball player with a ponytail and knee pads digging the ball: a low wide stance with both feet on the ground, both arms straight and joined in front, a volleyball resting on the forearms." + PERSON,
    "volleyball_3": P + "a volleyball setter: standing on both feet, knees slightly bent, both hands raised above the forehead with spread fingers, a volleyball resting on the fingertips of both hands." + PERSON,
    "volleyball_4": P + "a woman volleyball player preparing to serve: standing on both feet, one arm stretched forward with a volleyball on the palm, the other arm drawn back and up with an open hand." + PERSON,
    "volleyball_5": P + "a volleyball player blocking at the net: standing on the toes of both feet, body straight, both arms stretched straight up with open hands, a volleyball touching the palms." + PERSON,
    # handball
    "handball_2": P + "a woman handball player with a ponytail in the throw: one foot flat on the ground and the other on its toes behind, the throwing arm drawn back above the shoulder with a handball gripped in the hand, the other arm pointing forward." + PERSON,
    "handball_3": P + "a handball goalkeeper in long trousers and a long-sleeved jersey: feet wide apart and both on the ground, knees bent, both arms spread wide up and out with open hands, ready to block." + PERSON,
    "handball_4": P + "a handball player standing with feet apart and knees bent, holding a handball in one big hand stretched forward at chest height, the other arm out to the side, feinting." + PERSON,
    "handball_5": P + "a handball player celebrating: standing on both feet, one arm raised high holding a handball in the hand, the other fist clenched at the hip." + PERSON,
    # runners
    "runner_2": P + "a woman sprinter with a ponytail just after the finish line, slowing to a walk: both feet on the ground one before the other, in a running vest and shorts, both arms raised up in victory, fists closed." + PERSON,
    "runner_3": P + "a runner after the race standing proudly on both feet: a loose running singlet with a square race number bib pinned on the chest, running shorts, running shoes, a big winner's medal on a ribbon round the neck, one fist raised to shoulder height, the other hand on the hip." + PERSON,
    "runner_4": P + "a woman long-distance runner with short hair in a relaxed mid stride: upright body, one foot flat on the ground, the other on its toes behind, arms bent at the sides, a race number on the vest." + PERSON,
    "runner_5": P + "a relay runner in mid stride: one foot flat on the ground, the other on its toes behind, one arm stretched forward holding a thick short relay baton, the other arm back." + PERSON,
    # cyclists
    "cyclist_2": P + "a woman racing cyclist with a helmet and a braid riding a road bicycle, seen exactly from the side:" + BIKE + "; hands on the handlebars." + PERSON,
    "cyclist_3": P + "a mountain biker with a helmet standing on the pedals of a mountain bike with fat knobbly tyres, seen exactly from the side:" + BIKE + "." + PERSON,
    "cyclist_4": P + "a racing cyclist with a helmet winning: sitting upright on a road bicycle with both arms raised high in victory, seen from the side and slightly from the front:" + BIKE + "." + PERSON,
    "cyclist_5": P + "a cyclist with a helmet standing on both feet beside a bicycle, holding it by the handlebars with one hand, the other fist raised; the bicycle seen from the side:" + BIKE + "; the bicycle touches the cyclist's leg." + PERSON,
    # swimmers
    "swimmer_2": P + "a woman swimmer in a swimsuit, cap and goggles swimming butterfly: her upper body and both spread arms rising out of a solid thick sculpted wave that is the bottom of the statuette." + PERSON,
    "swimmer_3": P + "a swimmer in cap and goggles diving: the body stretched in a steep arc, arms and head already plunging into a solid thick sculpted splash of water that is the bottom of the statuette, legs together pointing up; the piece is clearly taller than wide." + PERSON,
    "swimmer_4": P + "a lean young swimmer of normal slim build (no bulging muscles) in knee-length swim jammers, a cap and goggles on the forehead, a medal on a ribbon round the neck, standing upright on both feet as a winner, one fist raised high, the other hand on the hip." + PERSON,
    "swimmer_5": P + "a woman swimmer in a swimsuit and cap standing upright on both feet, stretching both arms straight above the head with the hands together, in the streamline position before the dive." + PERSON,
    # skiers
    "skier_2": P + "a woman slalom skier with a helmet, goggles and a braid carving a turn: both thick wide skis flat on the ground side by side, knees bent, body leaning only slightly, short thick ski poles held close to the body pointing back." + PERSON,
    "skier_3": P + "a cross-country skier in a hat in the classic stride: both thick wide skis on the ground one before the other, one arm forward and one back, thick short ski poles as thick as his wrist reaching down to the ground." + PERSON,
    "skier_4": P + "a skier in a helmet and goggles standing on both feet in ski boots without skis on, as a winner: one arm holding a pair of thick wide skis upright beside him, standing on the ground, the other fist raised high." + PERSON,
    "skier_5": T + "a pair of thick wide skis standing upright and crossed like the letter X, a big ski helmet with ski goggles in front of the crossing, and a five-pointed star above it; everything fused into one thick solid sculpture on a round foot." + THING,
    # table tennis (table_tennis_2 is the pilot of the route: a low stance, the bat in one hand)
    "table_tennis_2": P + "a table tennis player in the middle of a forehand stroke: knees bent, feet wide apart and both flat on the ground, one hand holding a ping pong paddle by its short handle, the other arm free out to the side." + BAT + PERSON,
    "table_tennis_3": P + "a woman table tennis player with a ponytail playing a forehand: feet wide apart and both flat on the ground, knees bent, the right arm stretched out to the side and forward, holding a ping pong paddle by its short handle in one hand far from the body, the round blade pointing up, the left arm bent in front for balance." + BAT + PERSON,
    "table_tennis_4": P + "a woman table tennis player with short hair waiting for the serve: feet wide apart and both flat on the ground, knees bent, leaning forward, the left hand resting on the left knee, the right hand holding a ping pong paddle by its short handle out to the side of the body at hip height, the round blade clearly seen beside the body with empty space between the paddle and the body." + BAT + PERSON,
    "table_tennis_5": P + "a table tennis player about to serve: standing with feet apart and both flat on the ground, slightly bent forward, the left hand stretched forward flat and open with a small ball on the palm, the right hand holding a ping pong paddle by its short handle raised beside the shoulder, round blade up." + BAT + PERSON,
    "table_tennis_6": P + "a table tennis champion celebrating: standing on both feet, one arm raised high holding a ping pong paddle by its short handle with the round blade up, the other fist clenched at the chest." + BAT + PERSON,
    # darts
    "darts_2": P + "a darts player in a short-sleeved shirt aiming a throw: standing with one foot forward, both feet flat on the ground, the throwing hand raised at eye level holding one chunky thick dart between the fingers, the other hand down holding two more thick darts." + PERSON,
    "darts_3": P + "a woman darts player with a ponytail standing on both feet, one arm stretched forward after the throw with open fingers, the other hand at the waist holding two chunky thick darts." + PERSON,
    "darts_4": T + "three very thick chunky darts standing on their points close together in a fan, crossing and touching each other, their points sunk into a thick round disc; thick flights." + THING,
    "darts_5": T + "a dartboard as a thick solid disc with raised rings and segments, framed by a thick laurel wreath, three very thick chunky darts stuck close together in the middle, on a short thick neck with a wide round foot." + THING,
    # chess
    "chess_2": T + "a chess king piece, classic Staunton shape, tall, with a thick cross on its crown, a turned collar and a wide round foot." + THING,
    "chess_3": T + "a chess queen piece, classic Staunton shape, tall, with a coronet of thick rounded points and a small ball on top, a turned collar and a wide round foot." + THING,
    "chess_4": T + "a chess rook piece, classic Staunton shape: a sturdy castle tower with thick battlements on top, a turned collar and a wide round foot." + THING,
    "chess_5": T + "a chess bishop piece, classic Staunton shape, with a mitre head with a slanted groove and a small ball on top, a turned collar and a wide round foot." + THING,
    # fishing
    "fishing_2": T + "a big pike fish leaping upright out of a solid thick sculpted splash of water that is the bottom of the piece, body curved, mouth open, scales and fins in relief, the fins thick." + THING,
    "fishing_3": T + "a big carp fish leaping upright out of a solid thick sculpted wave with reeds that is the bottom of the piece, body curved, big scales in relief, the fins thick." + THING,
    "fishing_4": P + "a woman angler in a cap and a vest standing on both feet in rubber boots, proudly holding a big pike horizontally in both hands in front of her waist; no fishing rod, no line." + PERSON,
    "fishing_5": P + "an angler in a brimmed hat, a vest and tall rubber boots standing on both feet facing the viewer and smiling, proudly holding a big carp upright against his chest with both arms, the head of the fish up at his shoulder; no fishing rod, no line." + PERSON,
    # bowling
    "bowling_2": P + "a bowler releasing the ball: a low deep lunge with the front foot flat on the ground and the back knee and toes close to the ground, the bowling arm stretched down and forward with a bowling ball in the hand just above the ground, the other arm out to the side." + PERSON,
    "bowling_3": P + "a woman bowler with a ponytail standing on both feet before her approach, holding a bowling ball with both hands in front of the chest, looking ahead." + PERSON,
    "bowling_4": T + "a strike: a bowling ball crashing into a group of five thick bowling pins that lean and fall in different directions, all touching each other and the ball, on one thick round disc." + THING,
    "bowling_5": T + "one big bowling pin standing upright with a bowling ball with three finger holes leaning against it and a thick five-pointed star behind them, all joined, on one thick round disc." + THING,
    # pool
    "pool_2": P + "a pool billiards player in a waistcoat standing upright on both feet, one hand holding a billiard cue as thick as his wrist upright beside him with its butt on the ground, the other hand holding a billiard ball with the number 8 at chest height." + PERSON,
    "pool_3": P + "a woman pool billiards player with a ponytail in a waistcoat standing on both feet, arms crossed, a billiard cue as thick as her wrist held upright in the crook of her arm with its butt on the ground at her foot." + PERSON,
    "pool_4": T + "a big billiard eight ball (a sphere with a raised circle and the number 8) with two very thick short billiard cues crossed behind it and joined to it, on a short thick neck with a wide round foot." + THING,
    "pool_5": T + "a pool billiards triangle rack standing upright on one side, filled with fifteen thick billiard balls joined to each other and to the thick triangle frame, solid behind, on a wide thick foot." + THING,

    # ── round 3 (7 Dec 2026, docs/AX.md §22): five more figures a sport, unlike the five before them, and the new sport nohejbal ──
    # cups
    "cup_6": T + "a loving cup with THREE thick handles set evenly round a deep round bowl (one handle in the front middle, two at the back sides, all three seen), the cup seen a little from above; a thick stem with a ring and a wide round foot." + THING,
    "cup_7": T + "a winner's cup whose bowl is wrapped by a raised band of laurel leaves round its middle, two thick angular square handles, a thick stem and a wide stepped round foot." + THING,
    "cup_8": T + "an amphora-shaped winner's urn: a round belly, a narrow neck with a thick flared lip, the mouth closed by a solid flat disc just inside the lip (no hole), two thick upright handles from the shoulder to the neck, a thick stem and a wide round foot." + THING,
    "cup_9": T + "a wide winner's cup with a thick rolled rim, the bowl filled solid up to just under the rim (a flat solid top inside the rim), a big raised numeral 1 on the front of its bowl only (the back of the bowl plain), two thick C-shaped handles, a short stem with two rings and a wide round foot." + THING,
    "cup_10": T + "a torch cup: a goblet whose bowl is filled with thick solid stylised flames rising well above its rim, no handles, a thick stem and a wide round foot." + THING,
    # stars
    "star_6": T + "a thick five-pointed star standing on top of a globe (a sphere with raised continents), the globe on a short thick neck with a wide round foot." + THING,
    "star_7": T + "a thick five-pointed star cut like a gem with sharp bevelled facets, on top of a solid thick tapered octagonal column without any opening or slot, with a wide round foot." + THING,
    "star_8": T + "a strong forearm with a closed fist rising upright from a wide round foot, the fist holding up a thick five-pointed star above it, the star joined to the fist; correct fingers." + THING,
    "star_9": T + "a thick five-pointed star with a raised numeral 1 in its centre, set inside a thick ring that touches the star's five points, on a short thick neck with a wide round foot." + THING,
    "star_10": T + "a thick five-pointed star standing on the highest step of a three-step winners' podium with raised numerals 1, 2 and 3 on the fronts of the steps; the star is as tall as the podium." + THING,
    # medals and laurels
    "medal_6": T + "three round medals overlapping in a fan, the middle one the biggest, with raised numerals 1, 2 and 3, their thick ribbons joined at the top in one thick knot, standing on a short thick neck with a wide round foot." + THING,
    "medal_7": T + "an order of merit: a thick Maltese cross with a round centre bearing a raised five-pointed star, a small thick crown above the cross, standing upright on a short thick neck with a wide round foot." + THING,
    "medal_8": T + "a winged medal: a thick round medal with a raised numeral 1, two thick stylised feathered wings spreading up from its sides, on a short thick neck with a wide round foot." + THING,
    "medal_9": T + "a big round medal with a raised winner's cup in its centre, framed by a thick sunburst of short pointed rays round its rim, on a short thick neck with a wide round foot." + THING,
    "medal_10": T + "a big round medal with a raised lion's head in the middle and a raised twisted rope rim, a thick folded ribbon above it, standing on a short thick neck with a wide round foot." + THING,
    # the ball
    "ball_6": T + "a football (soccer ball) with raised panels sitting in the bowl of a small winner's cup with two thick handles, the ball half sunk into the bowl, the cup on a thick stem with a wide round foot." + THING,
    "ball_7": T + "a football (soccer ball) with raised panels flying up at the top of a thick curved trail of three bands that sweeps up from a wide round foot, like a comet." + THING,
    "ball_8": T + "a football (soccer ball) with raised panels resting in front of a small football goal whose back and sides are thick solid plates with a shallow engraved net pattern (nothing see-through), the ball touching the goal, all on one wide oval foot." + THING,
    "ball_9": T + "a football jersey standing upright, short sleeves, a big raised number 10 on its chest, a football (soccer ball) with raised panels at its bottom edge touching it, on a wide round foot." + THING,
    "ball_10": T + "a football (soccer ball) with raised panels sitting on top of a heraldic shield-shaped crest with a raised five-pointed star and a thick rim, the crest on a short thick neck with a wide round foot." + THING,
    # football
    "football_6": P + "a boy football (soccer) player about ten years old, child proportions, in a jersey, shorts and long socks, standing proudly with a ball held under one arm against his hip, the other hand giving a thumbs up." + PERSON,
    "football_7": P + "a football (soccer) player taking a throw-in: both feet flat on the ground side by side, body arched back, both hands holding the ball behind his head." + PERSON,
    "football_8": P + "a woman football (soccer) player with a ponytail celebrating a goal on her knees: kneeling upright on both knees, both arms spread wide, head up, a ball on the ground touching one knee." + PERSON,
    "football_9": P + "an older football coach with grey hair in a tracksuit jacket and long tracksuit trousers, a whistle on his chest, standing with arms crossed over the chest, one foot resting on a ball on the ground." + PERSON,
    "football_10": P + "a woman football (soccer) goalkeeper in gloves and a long-sleeved jersey kicking the ball out of her hands: standing on one foot, the other leg swung forward at knee height with the ball touching the instep, arms spread for balance." + PERSON,
    # ice hockey
    "hockey_6": P + "a boy ice hockey player about ten years old, child proportions, in full gear and a helmet with a face cage, standing on both skates holding a hockey stick as thick as his wrist across his body in both gloves, its blade on the ground." + PERSON,
    "hockey_7": P + "an ice hockey player kneeling on one knee, his helmet held under one arm against his hip, the other glove resting on the top of a hockey stick as thick as his wrist that stands upright beside him with its blade on the ground." + PERSON,
    "hockey_8": P + "a woman ice hockey player in full gear and helmet standing on both skates, lifting above her head with both gloves a classic winner's cup: a round bowl with two handles on a short stem; no stick." + PERSON,
    "hockey_9": P + "an ice hockey defenceman blocking a shot: down on one knee, the other skate flat on the ground, a hockey stick as thick as his wrist held in both gloves lying flat on the ground in front of him." + PERSON,
    "hockey_10": P + "an older ice hockey player with a moustache, in a jersey and a helmet without a visor, standing on both skates, a hockey stick as thick as his wrist laid across his shoulders behind his neck with both gloves draped over it." + PERSON,
    # the goalkeeper
    "hockey_goalie_6": P + "an ice hockey goalkeeper standing on both skates in big leg pads, smiling, holding his mask in one hand at his hip, the other hand holding a thick goalie stick upright beside him with the wide blade on the ground." + PERSON,
    "hockey_goalie_7": P + "an ice hockey goalkeeper celebrating a win: kneeling on both big leg pads and sitting back on his heels, the mask pushed up on top of his head, both arms raised high with the catching glove and the blocker, a thick goalie stick lying flat on the ground in front touching his pads." + PERSON,
    "hockey_goalie_8": P + "a small boy ice hockey goalkeeper about eight years old, child proportions, in oversized leg pads, a big mask with a cage, catching glove and blocker, standing in the ready stance, a thick goalie stick with its wide blade on the ground." + PERSON,
    "hockey_goalie_9": P + "an ice hockey goalkeeper in the mask leaning forward with both hands resting on the top of a thick goalie stick that stands upright in front of his leg pads, the wide blade on the ground, calm and confident." + PERSON,
    "hockey_goalie_10": P + "a woman ice hockey goalkeeper in a loose thick padded goalie jersey and chest protector (the body not seen through the clothes) in the butterfly position: kneeling with the big leg pads spread flat on the ground, mask on, the catching glove and the blocker raised in front of her chest, a thick goalie stick with its wide blade on the ground before the pads." + PERSON,
    # golf
    "golf_6": P + "a woman golfer in a polo shirt and a skirt at the address: bent forward from the hips, both hands together on the grip of a golf driver as thick as her wrist, its big club head on the ground behind a ball on a tee." + PERSON,
    "golf_7": P + "a golfer in a cap and a polo shirt with a golf glove on one hand, standing on both feet and smiling, holding a winner's cup with two handles up beside his head with both hands; a golf ball in the cup's bowl." + PERSON,
    "golf_8": P + "an older golfer with a flat cap and a V-neck pullover, raising his cap with one hand in greeting, the other hand on the grip of a putter as thick as his wrist whose head is on the ground beside his foot." + PERSON,
    "golf_9": P + "a golfer in a cap reading the green: crouching low on both feet, holding a putter as thick as his wrist across his knees in both hands, the flat L-shaped putter head clearly seen at its end, looking ahead." + PERSON,
    "golf_10": P + "a woman golfer in a visor standing on both feet with a golf bag on her shoulder held by its thick strap, three golf clubs with thick heads sticking up out of the bag, the other hand on her hip." + PERSON,
    # minigolf
    "minigolf_6": P + "a girl minigolf player about eight years old with two pigtails, child proportions, in a T-shirt and shorts, holding a short putter as thick as her wrist straight down in front of her with both hands, a ball at the putter's head, smiling." + PERSON,
    "minigolf_7": P + "an older man minigolf player with glasses, a cap and a cardigan, putting: bent slightly forward, both hands on the grip of a short putter as thick as his wrist that reaches down to the ground, a ball at its head." + PERSON,
    "minigolf_8": P + "a minigolf player in a T-shirt and shorts pointing ahead with one arm stretched out, the other hand holding a short putter as thick as his wrist upright beside him with its head on the ground." + PERSON,
    "minigolf_9": P + "a woman minigolf player with a ponytail celebrating: standing on both feet, holding a short minigolf putter as thick as her wrist horizontally above her head with both hands, its flat L-shaped putter head clearly seen at one end, a ball on the ground at her feet." + PERSON,
    "minigolf_10": P + "a minigolf player kneeling on one knee setting a ball on the ground with one hand, the other hand holding a short minigolf putter as thick as his wrist upright beside him by its grip, its flat L-shaped putter head on the ground." + PERSON,
    # tennis
    "tennis_6": P + "a man tennis player in a shirt and shorts hitting a volley at the net: crouched low, knees bent, both feet on the ground, the racket held out in front of the body at chest height in one hand." + RACKET + PERSON,
    "tennis_7": P + "a woman tennis player in a dress holding a winner's cup at her chest with both hands, a tennis racket tucked under her arm." + RACKET + PERSON,
    "tennis_8": P + "a boy tennis player about ten years old, child proportions, in a cap, a T-shirt and shorts, in the ready position: knees bent, both hands holding a tennis racket in front of him." + RACKET + PERSON,
    "tennis_9": P + "an older tennis player in classic long white trousers and a cable-knit sweater vest, standing on both feet, a tennis racket resting on his shoulder held by its handle, the other hand in his pocket." + RACKET + PERSON,
    "tennis_10": P + "a man tennis player hitting a one-handed backhand: feet apart and both on the ground, body turned, the racket arm stretched across and forward, the other arm back for balance." + RACKET + PERSON,
    # floorball
    "floorball_6": P + "a boy floorball player about ten years old, child proportions, in a jersey, shorts and knee socks, standing with a floorball stick as thick as his wrist upright beside him, its curved blade on the ground, a ball with round holes in his other hand at chest height." + PERSON,
    "floorball_7": P + "a floorball goalkeeper standing in the ready stance: feet apart and knees bent, padded long-sleeved jersey, long padded trousers, a helmet with a face cage, no stick, both open gloved hands in front at waist height." + PERSON,
    "floorball_8": P + "a floorball player kneeling on one knee as in a team photo, one hand holding a floorball stick as thick as his wrist upright beside him with its curved blade on the ground, the other hand on his knee, a ball with round holes beside the blade." + PERSON,
    "floorball_9": P + "a woman floorball player with a ponytail celebrating: standing on both feet, holding a floorball stick as thick as her wrist horizontally above her head with both hands." + PERSON,
    "floorball_10": P + "a floorball player taking a shot: body leaning forward, feet wide apart and both on the ground, a floorball stick as thick as his wrist in both hands swept low, its curved blade touching a ball with round holes on the ground." + PERSON,
    # basketball
    "basketball_6": P + "a woman basketball player with a ponytail protecting the ball: feet wide apart and both flat on the ground, knees bent, a basketball held tight under her chin with both hands, elbows out to the sides." + PERSON,
    "basketball_7": P + "a boy basketball player about ten years old, child proportions, dribbling: knees bent, one hand on top of a basketball at his side that touches the ground, the other arm out." + PERSON,
    "basketball_8": P + "a basketball player making a chest pass: one foot stepping forward, both feet on the ground, both hands pushing a basketball forward from the chest." + PERSON,
    "basketball_9": P + "a wheelchair basketball player sitting in a sports wheelchair with two big tilted wheels that are solid thick discs without spokes and a small front wheel, holding a basketball on his lap with both hands, the wheels touching the ground." + PERSON,
    "basketball_10": P + "a basketball player doing a lay-up: one knee raised high in front, the other foot FLAT on the ground, one arm stretched up holding a basketball above the head, the other arm bent in front." + PERSON,
    # volleyball
    "volleyball_6": P + "a woman beach volleyball player in a loose sports T-shirt and shorts, barefoot, standing on both feet with a volleyball held against her hip with one hand, the other hand in a small wave; nothing under her feet." + PERSON,
    "volleyball_7": P + "a volleyball libero kneeling on one knee with knee pads, both arms straight and joined in front, a volleyball resting on the forearms." + PERSON,
    "volleyball_8": P + "a man volleyball player in knee pads standing confidently on both feet, holding a volleyball in both hands in front of his chest." + PERSON,
    "volleyball_9": P + "a girl volleyball player about twelve years old, child proportions, with a ponytail and knee pads, serving underhand: one hand holding a volleyball on the open palm at waist height in front, the other arm drawn back low." + PERSON,
    "volleyball_10": P + "a man beach volleyball player in a tank top, shorts and a cap, barefoot, celebrating: both fists clenched at the chest, a volleyball under one foot on the ground." + PERSON,
    # handball
    "handball_6": P + "a woman handball player passing the ball low from the hip: feet apart and both on the ground, one arm swinging a handball forward beside the hip, the other arm out." + PERSON,
    "handball_7": P + "a handball goalkeeper in long trousers and a long-sleeved jersey making a split save: one leg stretched straight to the side flat on the ground, the other knee bent, both arms raised up and out with open hands." + PERSON,
    "handball_8": P + "a boy handball player about ten years old, child proportions, standing on both feet holding a handball in both hands in front of his chest." + PERSON,
    "handball_9": P + "a handball player passing over his head: feet apart and both on the ground, both hands holding a handball high above his head." + PERSON,
    "handball_10": P + "a woman handball player with a ponytail celebrating on one knee, one hand holding a handball up high, the other fist clenched at her chest." + PERSON,
    # runners
    "runner_6": P + "an older man marathon runner with a headband and a grey beard jogging easily: upright body, one foot flat on the ground, the other on its toes behind, arms bent, a race number on his vest." + PERSON,
    "runner_7": P + "a girl runner about ten years old, child proportions, in a T-shirt and shorts with a race number, in mid stride: one foot flat on the ground, the other on its toes behind, arms bent." + PERSON,
    "runner_8": P + "a woman runner in a loose running T-shirt that covers her belly and running shorts, standing on both feet, a laurel wreath worn as a crown on her head, both fists clenched in joy at chest height, smiling." + PERSON,
    "runner_9": P + "a runner crossing the finish line: chest pushed forward, both arms spread wide back like wings, one foot flat on the ground and the other on its toes behind." + PERSON,
    "runner_10": P + "a race walker in a vest and shorts: the front leg straight with its heel on the ground, the back foot on its toes, arms bent and swinging, hips turned." + PERSON,
    # cyclists
    "cyclist_6": P + "a BMX rider with a full-face helmet standing on the pedals of a small BMX bicycle, seen exactly from the side:" + BIKE + "; hands on the high handlebars." + PERSON,
    "cyclist_7": P + "a girl about ten years old, child proportions, in a helmet, riding a small bicycle, sitting on the saddle, both hands on the handlebars, seen exactly from the side:" + BIKE + "." + PERSON,
    "cyclist_8": P + "a woman time-trial cyclist with a long aero helmet crouched low on a time-trial bicycle with her forearms on the aero bars, seen exactly from the side:" + BIKE + "." + PERSON,
    "cyclist_9": P + "an older man in a flat cap riding upright on a classic touring bicycle with a basket, seen exactly from the side:" + BIKE + "; hands on the handlebars." + PERSON,
    "cyclist_10": P + "a racing cyclist with a helmet sprinting out of the saddle, standing on the pedals, the road bicycle leaning slightly, seen from the side:" + BIKE + "." + PERSON,
    # swimmers
    "swimmer_6": P + "a woman swimmer in a cap and goggles swimming freestyle: her head turned to breathe and one arm stretched forward, the upper body rising out of a solid thick sculpted wave that is the bottom of the statuette." + PERSON,
    "swimmer_7": P + "a girl swimmer about ten years old, child proportions, in a swimsuit, a cap and goggles on the forehead, standing on both feet holding a thick kickboard against her chest with both arms." + PERSON,
    "swimmer_8": P + "a lean young man swimmer of normal slim build (no bulging muscles) in knee-length swim jammers and a cap with goggles pushed up on it, standing on both feet, warming up: one arm stretched across his chest held at the elbow by the other hand, looking ahead with a calm readable face." + PERSON,
    "swimmer_9": P + "a swimmer doing breaststroke: head and shoulders rising out of a solid thick sculpted wave that is the bottom of the statuette, both hands together in front of the face." + PERSON,
    "swimmer_10": P + "a woman swimmer in a swimsuit and cap standing on her toes on both feet, both arms spread to the sides and slightly back, about to dive." + PERSON,
    # skiers
    "skier_6": P + "a ski jumper in a helmet and a ski suit landing in the telemark position: one knee forward, the other back, both very long thick wide skis flat on the ground side by side, arms spread to the sides." + PERSON,
    "skier_7": P + "a child skier about eight years old, child proportions, in a helmet and goggles in the snowplough: both thick wide skis on the ground in a V with the tips together, knees bent, short thick ski poles held at the sides." + PERSON,
    "skier_8": P + "a woman cross-country skier in a hat in the skating step: both thick narrow skis on the ground in a V, one leg pushing out, thick ski poles planted behind her." + PERSON,
    "skier_9": P + "an older skier in a knitted hat with a bobble and a jacket, standing upright on two thick wide skis on the ground, leaning on two thick ski poles planted in front of him with both hands." + PERSON,
    "skier_10": P + "a woman biathlete in a race suit and a hat standing on two thick narrow skis on the ground, aiming a thick sturdy sport rifle at the shoulder in the standing shooting position." + PERSON,
    # table tennis (it has six: the new ones are _7 ... _11)
    "table_tennis_7": P + "a woman table tennis player with a ponytail playing a backhand: feet apart and both flat on the ground, knees bent, the ping pong paddle held in front of her body at chest height, the round blade facing forward." + BAT + PERSON,
    "table_tennis_8": P + "a boy table tennis player about ten years old, child proportions, standing on both feet, holding a ping pong paddle by its short handle in one hand and a small ball in the other hand, smiling." + BAT + PERSON,
    "table_tennis_9": P + "an older man table tennis player with grey hair playing a forehand topspin: low stance, feet wide apart and both flat on the ground, the ping pong paddle swung up beside his head." + BAT + PERSON,
    "table_tennis_10": P + "a para table tennis player sitting in a wheelchair with two big wheels that are solid thick discs without spokes, the wheels touching the ground, one hand holding a ping pong paddle forward, the other hand on the wheel." + BAT + PERSON,
    "table_tennis_11": P + "a woman table tennis player chopping in defence: very low, feet wide apart and both flat on the ground, the ping pong paddle held low beside her knee, the other arm out for balance." + BAT + PERSON,
    # darts
    "darts_6": P + "an older darts player with a round belly in a polo shirt celebrating: standing on both feet, both fists raised, one fist holding a chunky thick dart." + PERSON,
    "darts_7": T + "one giant very thick chunky dart standing upright on its point, its point sunk into a wide round foot, four thick flights at the top." + THING,
    "darts_8": P + "a woman darts player standing on both feet, one hand raised at shoulder height holding three chunky thick darts fanned out, the other hand on her hip." + PERSON,
    "darts_9": T + "a thick five-pointed star with a small round dartboard with raised rings in its centre and one thick chunky dart stuck in the bullseye, on a short thick neck with a wide round foot." + THING,
    "darts_10": P + "a man darts player in a shirt aiming, seen from the side: leaning forward at the waist, front foot flat on the ground, the throwing hand at eye level holding one chunky thick dart." + PERSON,
    # chess
    "chess_6": T + "a chess pawn piece, classic Staunton shape, a ball head on a turned collar, a wide round foot; tall." + THING,
    "chess_7": T + "a chess king and a chess queen of classic Staunton shape standing side by side and touching along their whole height, on one shared wide round foot." + THING,
    "chess_8": T + "a chess knight standing in front of a small chessboard that stands upright behind it like a thick tablet with raised squares, both on one wide round foot." + THING,
    "chess_9": P + "a girl chess player about ten years old, child proportions, standing on both feet, holding a big chess king piece in both hands in front of her chest, smiling." + PERSON,
    "chess_10": T + "a modern stylised chess king: a tall faceted body, a crown of thick points and a thick cross on top, a wide round foot." + THING,
    # fishing
    "fishing_6": T + "a big brown trout leaping out of a solid thick sculpted splash of water that is the bottom of the piece, its body arched sideways in an S, spots and scales in relief, mouth closed, the fins and the tail thick." + THING,
    "fishing_7": P + "a boy angler about ten years old, child proportions, in a cap and rubber boots, standing on both feet holding up a fish in both hands in front of his chest, smiling; no fishing rod." + PERSON,
    "fishing_8": P + "an angler in a vest kneeling on one knee releasing a big carp: holding it horizontally in both hands just above a solid thick sculpted wave that is the bottom of the statuette, the carp touching the wave; no fishing rod." + PERSON,
    "fishing_9": P + "an older angler with a grey beard and a brimmed hat, standing on both feet in rubber boots, holding a big zander fish upright against his chest with both hands; no fishing rod." + PERSON,
    "fishing_10": P + "a woman angler with a braid kneeling on one knee, holding a big carp horizontally in both arms in front of her; no fishing rod." + PERSON,
    # bowling (ninepins: the balls are smooth, without finger holes, docs/AX.md §16)
    "bowling_6": P + "a bowler celebrating a strike: kneeling on one knee, both fists raised, a smooth bowling ball without finger holes on the ground touching his knee." + PERSON,
    "bowling_7": P + "an older man bowler in a polo shirt standing on both feet, holding a smooth bowling ball without finger holes in both hands at his chest, looking ahead at the pins." + PERSON,
    "bowling_8": T + "one big bowling pin with a thick raised laurel wreath round its neck and a raised five-pointed star on its belly, on a wide round foot." + THING,
    "bowling_9": T + "a smooth bowling ball without finger holes resting on top of three thick bowling pins that stand close together and touch each other, on one thick round disc." + THING,
    "bowling_10": P + "a woman bowler releasing a smooth ball without finger holes: a low lunge with the front foot flat on the ground, the back knee near the ground, the bowling arm forward with the ball on the ground touching her hand." + PERSON,
    # pool
    "pool_6": P + "a pool billiards player in a waistcoat chalking the tip of a billiard cue as thick as his wrist, the cue upright with its butt on the ground, standing on both feet." + PERSON,
    "pool_7": P + "a woman pool billiards player with a ponytail standing on both feet, leaning with both hands on the top of a billiard cue as thick as her wrist that stands upright in front of her, its butt on the ground." + PERSON,
    "pool_8": T + "a big billiard eight ball (a sphere with a raised circle and the number 8) inside a thick laurel wreath that rises round it from a short thick stem with a wide round foot." + THING,
    "pool_9": P + "an older snooker player with grey hair in a waistcoat and a bow tie standing on both feet, holding a long billiard cue DIAGONALLY across his chest with both hands, from low at his left hip up past his right shoulder, like a guard of honour; the cue as thick as his wrist, its thin end above his shoulder close to his head." + PERSON,
    "pool_10": T + "a big billiard eight ball (a sphere with a raised circle and the number 8) sitting on top of a thick five-pointed star that stands on a wide round foot." + THING,
    # nohejbal, a sport of its own (7 Dec 2026): `nohejbal_1` is built as `nohejbal` (build nohejbal --raw v_nohejbal_1.glb)
    "nohejbal_1": P + "a nohejbal player hitting the smash, the scissor kick: standing on one leg, the other leg raised high above his head kicking a football (soccer ball) with the sole of the foot, the ball touching that foot above head height, arms spread for balance." + NOHEJ + PERSON,
    "nohejbal_2": P + "a nohejbal player heading the ball: both feet on the ground, knees slightly bent, leaning back a little, a football (soccer ball) touching his forehead, arms out to the sides." + NOHEJ + PERSON,
    "nohejbal_3": P + "a nohejbal player receiving the ball with the inside of his foot: standing on one foot, the other leg lifted with the knee bent and turned out, a football (soccer ball) touching the inside of that foot at knee height, arms out." + NOHEJ + PERSON,
    "nohejbal_4": P + "a nohejbal player juggling the ball on his thigh: the standing foot flat on the ground, the other knee raised high so that the thigh is level at hip height and the lower leg hangs down, a football (soccer ball) resting on the TOP of that thigh near the knee, arms out for balance." + NOHEJ + PERSON,
    "nohejbal_5": P + "a woman nohejbal player with a ponytail volleying the ball: the standing foot FLAT on the ground (not jumping), the other leg swung up in front at hip height, a football (soccer ball) touching the top of that foot, arms out for balance." + NOHEJ + PERSON,
}


def log_add(row):
    """One line a step (appended: two runs may write at once)."""
    os.makedirs(WORK, exist_ok=True)
    with open(LOG, "a", encoding="utf-8") as fh:
        fh.write(json.dumps(row) + chr(10))


def names_of(arg):
    """'all', a key (every variant of it), or names divided by commas."""
    if arg == "all":
        return list(CONCEPTS)
    out = []
    for a in arg.split(","):
        out += [a] if a in CONCEPTS else [n for n in CONCEPTS if n.rsplit("_", 1)[0] == a]
    return out


def concept_path(name):
    return os.path.join(WORK, "v_%s.concept.png" % name)


def raw_path(name):
    return os.path.join(WORK, "v_%s.glb" % name)


def concept(name, prompt=None):
    """One concept picture from the words (Gemini)."""
    key = tg.env("GEMINI_API_KEY")
    if not key:
        raise SystemExit("GEMINI_API_KEY is not set in .env")
    text = prompt or CONCEPTS[name]
    body = json.dumps({"contents": [{"parts": [{"text": text}]}], "generationConfig": {"responseModalities": ["TEXT", "IMAGE"], "imageConfig": {"aspectRatio": "3:4"}}}).encode()
    url = "https://generativelanguage.googleapis.com/v1beta/models/%s:generateContent" % IMAGE_MODEL
    last = ""
    for attempt in range(4):
        req = urllib.request.Request(url, data=body, headers={"x-goog-api-key": key, "Content-Type": "application/json"})
        try:
            data = json.loads(urllib.request.urlopen(req, timeout=180).read())
        except urllib.error.HTTPError as e:
            last = "HTTP %s: %s" % (e.code, e.read()[:200].decode("utf-8", "ignore"))
            time.sleep(8 * (attempt + 1))
            continue
        except Exception as e:  # noqa: BLE001 - a passing fault of the network: asked again
            last = str(e)[:200]
            time.sleep(5)
            continue
        for p in (data.get("candidates") or [{}])[0].get("content", {}).get("parts", []):
            inline = p.get("inlineData") or p.get("inline_data")
            if inline and inline.get("data"):
                from PIL import Image
                os.makedirs(WORK, exist_ok=True)
                Image.open(io.BytesIO(base64.b64decode(inline["data"]))).convert("RGB").save(concept_path(name))
                log_add({"name": name, "step": "concept", "prompt": text, "at": time.strftime("%Y-%m-%d %H:%M:%S")})
                return concept_path(name)
        last = "no picture in the answer: %s" % json.dumps(data)[:200]
        time.sleep(3)
    print(name, "CONCEPT FAILED:", last, flush=True)
    return None


def concepts(names, again=False, prompt=None):
    todo = [n for n in names if again or not os.path.isfile(concept_path(n))]
    for n in todo:              # one after another: the log file is written by each
        print(n, "->", concept(n, prompt), flush=True)


def csheet(out, names, cell=420):
    from PIL import Image, ImageDraw
    names = [n for n in names if os.path.isfile(concept_path(n))]
    if not names:
        print("no concept pictures yet")
        return
    cols = min(4, len(names))
    rows = -(-len(names) // cols)
    img = Image.new("RGB", (cols * cell, rows * (cell * 4 // 3 + 20)), (255, 255, 255))
    d = ImageDraw.Draw(img)
    for i, n in enumerate(names):
        im = Image.open(concept_path(n)).convert("RGB")
        im.thumbnail((cell, cell * 4 // 3))
        x, y = (i % cols) * cell, (i // cols) * (cell * 4 // 3 + 20)
        img.paste(im, (x, y))
        d.text((x + 6, y + cell * 4 // 3 + 4), n, fill=(0, 0, 0))
    img.save(out)
    print(out)


def upload(path):
    import requests
    r = requests.post(tg.env("TRIPO_BASE_URL", "https://openapi.tripo3d.ai").rstrip("/") + "/v3/files", headers={"Authorization": "Bearer " + tg.env("TRIPO_API_KEY")},
                      files={"file": ("concept.png", open(path, "rb"), "image/png")}, timeout=120)
    token = (r.json().get("data") or {}).get("file_token") if r.status_code == 200 else None
    if not token:
        raise SystemExit("upload failed: HTTP %s %s" % (r.status_code, r.text[:200]))
    return token


def start_model(n):
    """One image-to-model task, or None when the generator says too many run at once (HTTP 429: asked again later)."""
    try:
        made = tg.api("POST", "/v3/generation/image-to-model", {"file": {"type": "png", "file_token": upload(concept_path(n))}, "model": tg.env("TRIPO_MODEL", "v3.1-20260211"),
                                                                "texture": False, "pbr": False, "export_uv": False, "geometry_quality": "detailed"})
    except SystemExit as e:
        if "HTTP 429" in str(e):
            return None
        raise
    task = (made.get("data") or {}).get("task_id")
    if not task:
        raise SystemExit("no task for %s: %s" % (n, str(made.get("message"))[:200]))
    log_add({"name": n, "step": "model", "task": task, "at": time.strftime("%Y-%m-%d %H:%M:%S")})
    print(n, "started", flush=True)
    return task


def take(n, task):
    """Polls a task once: True when it is over (the raw GLB downloaded, or failed)."""
    try:
        d = tg.api("GET", "/v3/tasks/" + task).get("data") or {}
    except SystemExit:
        return False
    status = d.get("status")
    if status in ("queued", "running"):
        return False
    url = (d.get("output") or {}).get("model_url") or (d.get("output") or {}).get("base_model_url")
    if status != "success" or not url:
        print(n, "FAILED:", status, flush=True)
        return True
    urllib.request.urlretrieve(url, raw_path(n) + ".part")       # whole or not at all: a build may be waiting for the file
    os.replace(raw_path(n) + ".part", raw_path(n))
    print(n, "done", os.path.getsize(raw_path(n)), "bytes", flush=True)
    return True


def models(names, again=False, batch=6):
    """The request the app sends for a photo (TripoGenerator::fromImage): geometry only, detailed. 40 credits each.
    At most `batch` tasks run at once (the generator refuses more than about ten for the key, HTTP 429): a new one starts when one ends."""
    todo = [n for n in names if os.path.isfile(concept_path(n)) and (again or not os.path.isfile(raw_path(n)))]
    waiting = {}
    started = time.time()
    while (todo or waiting) and time.time() - started < 7200:
        while todo and len(waiting) < batch:
            task = start_model(todo[0])
            if task is None:
                break
            waiting[todo.pop(0)] = task
        time.sleep(8)
        for n, task in list(waiting.items()):
            if take(n, task):
                del waiting[n]
    for n in waiting:
        print(n, "TIMEOUT (task still running)")


def fetch(names):
    """The raw model of the last task logged for a name, when the run that started it did not wait for it (no new task, no credits)."""
    rows = [json.loads(line) for line in open(LOG, encoding="utf-8")]
    for n in names:
        tasks = [r["task"] for r in rows if r.get("name") == n and r.get("step") == "model"]
        if not tasks:
            print(n, "no task logged")
            continue
        while not take(n, tasks[-1]):
            time.sleep(8)


def splat(m, azim=0.0, elev=10.0, size=520, n=1200000, fit=1.06):
    """A depth-correct picture of a mesh that stands Z up with its front to -Y: points of the surface with their normals,
    the nearest point of every pixel shaded. `azim` turns the model about Z. RGBA array."""
    import numpy as np
    pts, fi = m.sample(n, return_index=True)
    nor = m.face_normals[fi]
    a, e = np.radians(azim), np.radians(elev)
    rz = np.array([[np.cos(a), -np.sin(a), 0], [np.sin(a), np.cos(a), 0], [0, 0, 1]])
    rx = np.array([[1, 0, 0], [0, np.cos(e), -np.sin(e)], [0, np.sin(e), np.cos(e)]])
    r = rx @ rz
    p, q = pts @ r.T, nor @ r.T
    c = (p.min(0) + p.max(0)) / 2
    span = max(p[:, 0].max() - p[:, 0].min(), p[:, 2].max() - p[:, 2].min()) * fit
    ix = np.clip((((p[:, 0] - c[0]) / span + 0.5) * (size - 1)).round().astype(int), 0, size - 1)
    iy = np.clip(((0.5 - (p[:, 2] - c[2]) / span) * (size - 1)).round().astype(int), 0, size - 1)
    pix = iy * size + ix
    order = np.lexsort((p[:, 1], pix))
    sel = order[np.r_[True, pix[order][1:] != pix[order][:-1]]]
    light = np.array([-0.45, -0.75, 0.5])
    light /= np.linalg.norm(light)
    fill = np.array([0.6, -0.5, 0.1])
    fill /= np.linalg.norm(fill)
    depth = np.full(size * size, np.inf)
    tone = np.zeros(size * size)
    depth[pix[sel]] = p[sel, 1]
    tone[pix[sel]] = np.clip(q[sel] @ light, 0, 1) * 0.6 + np.clip(q[sel] @ fill, 0, 1) * 0.18 + 0.28
    depth, tone = depth.reshape(size, size), tone.reshape(size, size)
    # a pixel no point of the front surface fell into shows the far side through a pinhole: it takes the nearer neighbour
    gap = span / size * 4
    for _ in range(2):
        best_d, best_t = depth.copy(), tone.copy()
        for dy in (-1, 0, 1):
            for dx in (-1, 0, 1):
                nd, nt = np.roll(depth, (dy, dx), (0, 1)), np.roll(tone, (dy, dx), (0, 1))
                take = nd < best_d - gap
                best_d[take], best_t[take] = nd[take], nt[take]
        seen = np.isfinite(depth)
        depth, tone = np.where(seen, best_d, depth), np.where(seen, best_t, tone)
    img = np.zeros((size, size, 4), dtype=np.uint8)
    seen = np.isfinite(depth)
    img[seen, :3] = np.clip(tone[seen][:, None] * np.array([236, 190, 64])[None, :], 0, 255).astype(np.uint8)
    img[seen, 3] = 255
    return img


def load_raw(glb, turns=3):
    """A raw GLB of the generator (Y up, front to +X) as the build will set it: Z up, front to -Y, 100 mm. To look at only."""
    import numpy as np
    import trimesh
    m = trimesh.load(glb, force="mesh")
    m.apply_transform(trimesh.transformations.rotation_matrix(np.pi / 2, [1, 0, 0]))
    if turns:
        m.apply_transform(trimesh.transformations.rotation_matrix(np.pi / 2 * turns, [0, 0, 1]))
    m.apply_scale(100.0 / float(m.extents[2]))
    return m


def review(out, names, turns=3, size=400, views=((0, 8), (55, 10))):
    from PIL import Image, ImageDraw
    names = [n for n in names if os.path.isfile(raw_path(n))]
    cols = 2
    rows = -(-len(names) // cols)
    w = size * len(views)
    img = Image.new("RGB", (cols * w, rows * (size + 18)), (255, 255, 255))
    d = ImageDraw.Draw(img)
    for i, n in enumerate(names):
        m = load_raw(raw_path(n), turns)
        x, y = (i % cols) * w, (i // cols) * (size + 18)
        for j, (az, el) in enumerate(views):
            im = Image.fromarray(splat(m, az, el, size, 700000), "RGBA")
            img.paste(im, (x + j * size, y), im)
        d.text((x + 6, y + size + 3), "%s  %s" % (n, [round(float(v)) for v in m.extents]), fill=(0, 0, 0))
    img.save(out)
    print(out)


def thumb(m, path, size=300):
    """The picture of a tile: the figure from the front, a little from the side and from above, filling the square. Transparent PNG."""
    from PIL import Image
    big = Image.fromarray(splat(m, 22, 10, size * 3, 1500000, 1.04), "RGBA")
    # a point picture has pinholes where the surface is steep to the eye: closed by the shrinking itself (3 x 3 pixels to one)
    # gold in a few shades: a palette picture is a quarter of the size (the window shows two dozen at once)
    big.resize((size, size), Image.LANCZOS).quantize(colors=96, method=Image.FASTOCTREE, dither=Image.Dither.NONE).save(path, optimize=True)


def files(out):
    """Every figure that lies in the folder: the keys of round 2 in their order, each followed by its variants."""
    have = {f[:-4] for f in os.listdir(out) if f.endswith(".stl")}
    rows = []
    for key in tg.PROMPTS:
        rows.append((key, [n for n in [key] + ["%s_%d" % (key, i) for i in range(2, 30)] if n in have]))
    return rows


def stand(out):
    """How each figure stands: the footprint (the lowest tenth), how far the centre of mass lies from the footprint's box, the thinnest place."""
    import numpy as np
    import trimesh
    _, pet_kind, _ = tg._engine()
    for key, names in files(out):
        for n in names:
            m = trimesh.load(os.path.join(out, n + ".stl"), force="mesh")
            low = m.vertices[m.vertices[:, 2] < 10.0]
            lo, hi = low[:, :2].min(0), low[:, :2].max(0)
            com = m.center_mass[:2]
            off = float(np.max(np.maximum(lo - com, com - hi)))       # > 0: the centre of mass is outside the box of the feet
            rep = tg.report(m, pet_kind)
            ok = rep["watertight"] and rep["bodies"] == 1 and rep["z0"] == 0 and rep["faces"] <= 150000 and rep["thinnest_mm_at_80"] >= tg.SAFE_MM and abs(rep["extents"][2] - 100) < 0.05
            print("%-18s %s foot %3.0f x %3.0f mm  com %+5.1f mm %s  thin %.1f  faces %d  ext %s" % (
                n, "ok " if ok else "BAD", hi[0] - lo[0], hi[1] - lo[1], off, "OUTSIDE" if off > 0 else "inside", rep["thinnest_mm_at_80"], rep["faces"], rep["extents"]), flush=True)


def closed(out):
    """For the test of the gallery (tests/Feature/TrophyTest.php), in one run: one JSON object, every figure's closedness, bodies, triangles, lowest z, height."""
    import trimesh
    rows = {}
    for key, names in files(out):
        for n in names:
            m = trimesh.load(os.path.join(out, n + ".stl"), force="mesh")
            rows[n] = {"watertight": bool(m.is_watertight), "bodies": len(m.split(only_watertight=False)), "faces": len(m.faces),
                       "z0": round(float(m.bounds[0][2]), 3), "height": round(float(m.extents[2]), 2)}
    print(json.dumps(rows))


def thumbs(out, names=None):
    import trimesh
    for key, all_names in files(out):
        for n in all_names:
            if names and n not in names:
                continue
            thumb(trimesh.load(os.path.join(out, n + ".stl"), force="mesh"), os.path.join(out, n + ".png"))
            print(n, flush=True)


def sheets(prefix, out, per=6, cell=300):
    """Contact sheets: one row a sport, its variants side by side with the key under each."""
    from PIL import Image, ImageDraw, ImageFont
    try:
        font = ImageFont.truetype(os.path.join(tg.ROOT, "vendor", "dompdf", "dompdf", "lib", "fonts", "DejaVuSans-Bold.ttf"), 15)
    except Exception:  # noqa: BLE001
        font = ImageFont.load_default()
    rows = [r for r in files(out) if r[1]]
    cols = max(len(r[1]) for r in rows)
    made = []
    for s in range(0, len(rows), per):
        part = rows[s:s + per]
        img = Image.new("RGB", (cols * cell, len(part) * (cell + 26)), (255, 255, 255))
        d = ImageDraw.Draw(img)
        for j, (key, names) in enumerate(part):
            for i, n in enumerate(names):
                x, y = i * cell, j * (cell + 26)
                p = os.path.join(out, n + ".png")
                if os.path.isfile(p):
                    im = Image.open(p).convert("RGBA").resize((cell, cell))
                    img.paste(im, (x, y), im)
                d.text((x + 8, y + cell + 3), n, fill=(0, 0, 0), font=font)
        path = "%s%d.png" % (prefix, s // per + 1)
        img.save(path)
        made.append(path)
        print(path)
    return made


def join(name, least=0.002):
    """A ball, a puck or a star the generator left beside the figure as a body of its own (the build keeps the main body alone and
    would drop it): every loose body of at least `least` of the main volume is moved to bite 1.5 mm into the main one and united
    with it. Written over the normalized file of the raw model, so the next `build <name>` starts from it."""
    import numpy as np
    import trimesh
    from scipy.spatial import cKDTree
    mesh_tool, _pet_kind, _figures = tg._engine()
    path = os.path.splitext(raw_path(name))[0] + ".normalized.stl"
    if not os.path.isfile(path):
        raise SystemExit("build %s first: there is no normalized file yet" % name)
    parts = sorted(trimesh.load(path, force="mesh").split(only_watertight=False), key=lambda q: -abs(float(q.volume)))
    main_body, whole, tree, moved = parts[0], mesh_tool.as_manifold(parts[0]), cKDTree(parts[0].vertices), []
    for q in parts[1:]:
        if abs(float(q.volume)) < least * abs(float(main_body.volume)):
            continue
        pts = q.vertices[:: max(1, len(q.vertices) // 4000)]
        dist, idx = tree.query(pts)
        i = int(np.argmin(dist))
        gap = float(dist[i])
        step = (main_body.vertices[idx[i]] - pts[i]) / (gap + 1e-9) * (gap + 1.5)
        q = q.copy()
        q.apply_translation(step)
        whole = whole + mesh_tool.as_manifold(q)
        moved.append({"gap_mm": round(gap, 2), "size_mm": [round(float(v), 1) for v in q.extents]})
    joined = mesh_tool.from_manifold(whole)
    if not joined.is_watertight:
        raise SystemExit("the union is not closed")
    joined.export(path)
    os.utime(path, None)
    log_add({"join": name, "moved": moved})
    print(json.dumps({"name": name, "joined": moved, "bodies": len(joined.split(only_watertight=False))}))


def thin_parts(m):
    """
    Only the thin parts of a figure are made up (the owner, 3 Dec 2026: "zesilování jen tenkých částí"; docs/AX.md §13).
    pet_kind.thicken grows the whole body and melts the face, the hands and the folds of every figure that holds a stick.

    The parts are found the way pet_kind.thinnest measures them, on the figure at the 80 mm it is checked at: the body is
    opened with balls of growing size up to the safe diameter, and every long rod a ball cannot enter (a stick, a club, a cue,
    a ski pole, a racket's neck, a tube of a bicycle, the blade of a skate) is kept with the diameter it was found at. Each
    is wrapped in a sleeve as much thicker as it lacks; the sleeve is a level of a smoothed distance field, so its ends are
    round and run out on the body beside the rod. The sleeves are united with the untouched mesh: nothing else moves.
    The grid is the one pet_kind.thinnest measures on, so what it would object to is what is found.
    Returns (mesh, note); the mesh is one closed body and measures at least the safe diameter, or the note says what it does.
    """
    import numpy as np
    import trimesh
    from scipy import ndimage
    from skimage import measure
    mesh_tool, pet_kind, _ = tg._engine()
    scale = tg.CHECK_AT / float(m.extents[2])
    c = m.copy()
    c.apply_scale(scale)
    size = float(max(c.extents))
    pitch = max(0.3, size / 230.0)
    full = np.ones((3, 3, 3), dtype=bool)
    long_enough = max(6.0, 0.1 * size)
    note = {"parts": []}
    out = m
    for aim in (tg.SAFE_MM + 0.5, tg.SAFE_MM + 0.9, tg.SAFE_MM + 1.3):
        pad = int(np.ceil((aim / 2.0 + 2.0) / pitch)) + 3
        solid, origin = pet_kind._grid(c, pitch, pad)
        inside = ndimage.distance_transform_edt(solid).astype(np.float32) * pitch
        grow = np.zeros(solid.shape, dtype=np.float32)
        parts = []
        step = max(0.25, pitch * 0.6)
        radius = max(0.5, pitch)
        while 2 * radius <= aim + 1e-6:
            core = inside > radius
            lost = solid & (ndimage.distance_transform_edt(~core).astype(np.float32) * pitch > radius + 0.6 * pitch)
            labels, count = ndimage.label(lost, structure=full)
            del lost
            for k, box in enumerate(ndimage.find_objects(labels), start=1):
                if max((q.stop - q.start) for q in box) * pitch < long_enough:
                    continue
                here = labels[box] == k
                pts = np.argwhere(here) * pitch
                spans = np.sqrt(np.maximum(np.linalg.eigvalsh(np.cov((pts - pts.mean(0)).T)), 0.0)) * 3.46
                # the test of pet_kind.thinnest, a little wider: its grid is filled from random points and differs a little each time
                if not (spans[2] >= 0.9 * long_enough and spans[0] >= 0.85 * radius and spans[1] <= 4.8 * radius):
                    continue
                g = aim / 2.0 - (radius - step) + 0.1
                view = grow[box]
                fresh = here & (view < g)
                if fresh.any():
                    if not (here & (view > 0)).any():
                        parts.append({"long_mm": round(float(spans[2]), 1), "was_mm": round(2 * radius, 1), "added_mm": round(g, 2)})
                    view[fresh] = g
            del labels
            radius += step
        if not parts:
            return m, note
        # one rod is found in pieces of different diameters (a cue tapers): the sleeve takes the most of what lies within
        # 3 mm and runs smoothly from one piece to the next, or it would be a row of beads
        kept = grow > 0
        near = int(round(3.0 / pitch)) | 1
        most = ndimage.maximum_filter(grow, size=near)
        even = ndimage.gaussian_filter(np.where(kept, most, 0.0).astype(np.float32), 1.5 / pitch) / np.maximum(ndimage.gaussian_filter(kept.astype(np.float32), 1.5 / pitch), 1e-6)
        grow = np.where(kept, np.maximum(grow, even), 0.0).astype(np.float32)
        del most, even
        dist, idx = ndimage.distance_transform_edt(~kept, return_indices=True)
        field = dist.astype(np.float32) * pitch - grow[idx[0], idx[1], idx[2]]
        del dist, idx
        field = ndimage.gaussian_filter(field, 1.0)
        verts, faces, _, _ = measure.marching_cubes(field, level=0.0)
        sleeve = trimesh.Trimesh((verts * pitch + origin) / scale, faces, process=True)
        if sleeve.volume < 0:
            sleeve.invert()
        whole = mesh_tool.as_manifold(m)
        for piece in sleeve.split(only_watertight=True):
            whole = whole + mesh_tool.as_manifold(piece)
        out = mesh_tool.from_manifold(whole)
        bodies = out.split(only_watertight=False)
        if len(bodies) > 1:
            out = max(bodies, key=lambda q: abs(float(q.volume)))
        if not out.is_watertight:
            raise SystemExit("the sleeves did not close with the body")
        # measured twice: the grid of the measure is filled from random points, a part at the limit passes one time and not the next
        note.update({"parts": parts, "aim_mm": aim, "thinnest_mm_at_80": min(tg.thin_at(out, pet_kind), tg.thin_at(out, pet_kind))})
        if note["thinnest_mm_at_80"] >= tg.SAFE_MM:
            break
    return out, note


def main(argv):
    def opt(name, default=None, cast=str):
        return cast(argv[argv.index(name) + 1]) if name in argv else default
    out = opt("--out", tg.OUT)
    again = "--again" in argv
    if len(argv) >= 2 and argv[0] == "concept":
        concepts(names_of(argv[1]), again, opt("--prompt"))
    elif len(argv) >= 3 and argv[0] == "csheet":
        csheet(argv[1], names_of(argv[2]))
    elif len(argv) >= 2 and argv[0] == "model":
        models(names_of(argv[1]), again, opt("--batch", 6, int))
    elif len(argv) >= 2 and argv[0] == "fetch":
        fetch(names_of(argv[1]))
    elif len(argv) >= 3 and argv[0] == "review":
        review(argv[1], argv[2].split(","), opt("--turns", 3, int))
    elif len(argv) >= 2 and argv[0] == "build":
        tilt = opt("--tilt")
        tg.build(argv[1], opt("--raw", raw_path(argv[1])), out, opt("--turns", 3, int), opt("--cut", 0.02, float), opt("--grow", None, float), opt("--faces", tg.FACES, int),
                 [float(v) for v in tilt.split(",")] if tilt else None, None if "--whole" in argv else thin_parts)
        import trimesh
        thumb(trimesh.load(os.path.join(out, argv[1] + ".stl"), force="mesh"), os.path.join(out, argv[1] + ".png"))
    elif len(argv) >= 2 and argv[0] == "join":
        join(argv[1], opt("--least", 0.002, float))
    elif argv and argv[0] == "closed":
        closed(out)
    elif argv and argv[0] == "stand":
        stand(out)
    elif argv and argv[0] == "thumbs":
        thumbs(out, argv[1].split(",") if len(argv) > 1 and not argv[1].startswith("--") else None)
    elif len(argv) >= 2 and argv[0] == "sheets":
        sheets(argv[1], out)
    else:
        print(__doc__)


if __name__ == "__main__":
    main(sys.argv[1:])
