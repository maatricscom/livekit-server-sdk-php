//go:build ignore

// Emits reference JWTs from livekit/protocol's own auth package, so the PHP
// implementation can be asserted against the code the server actually runs.
//
//	go mod init fixtures && go get github.com/livekit/protocol@v1.56.0
//	go run bin/generate-jwt-fixtures.go > tests/Fixtures/go-tokens.json
package main

import (
	"encoding/json"
	"fmt"
	"time"

	"github.com/livekit/protocol/auth"
	"github.com/livekit/protocol/livekit"
)

func main() {
	const key, secret = "devkey", "secret-that-is-long-enough-for-hs256"

	canPublish := false
	yes, no := true, false

	everyVideoGrant := &auth.VideoGrant{
		RoomCreate:            true,
		RoomList:              true,
		RoomRecord:            true,
		RoomAdmin:             true,
		RoomJoin:              true,
		Room:                  "my-room",
		CanPublish:            &no,
		CanSubscribe:          &yes,
		CanPublishData:        &no,
		CanUpdateOwnMetadata:  &yes,
		IngressAdmin:          true,
		Hidden:                true,
		Recorder:              true,
		Agent:                 true,
		CanSubscribeMetrics:   &no,
		CanManageAgentSession: &yes,
		DestinationRoom:       "other-room",
	}
	everyVideoGrant.SetCanPublishSources([]livekit.TrackSource{
		livekit.TrackSource_CAMERA,
		livekit.TrackSource_SCREEN_SHARE_AUDIO,
	})
	everyVideoGrant.SetCanReceiveSensitiveData([]livekit.SensitivityClass{
		livekit.SensitivityClass_SC_CALL_INPUT,
	})

	cases := map[string]*auth.AccessToken{
		"join_room": auth.NewAccessToken(key, secret).
			SetIdentity("alice").
			SetName("Alice").
			SetValidFor(6 * time.Hour).
			SetVideoGrant(&auth.VideoGrant{RoomJoin: true, Room: "my-room"}),

		"publish_denied": auth.NewAccessToken(key, secret).
			SetIdentity("bob").
			SetValidFor(time.Hour).
			SetVideoGrant(&auth.VideoGrant{RoomJoin: true, Room: "my-room", CanPublish: &canPublish}),

		"room_admin": auth.NewAccessToken(key, secret).
			SetValidFor(10 * time.Minute).
			SetVideoGrant(&auth.VideoGrant{RoomAdmin: true, Room: "my-room"}),

		"sip_call": auth.NewAccessToken(key, secret).
			SetValidFor(10 * time.Minute).
			SetVideoGrant(&auth.VideoGrant{}).
			SetSIPGrant(&auth.SIPGrant{Call: true}),

		// Every claim and every grant field there is. LiveKit ignores a name it does not
		// know, so one spelled differently in PHP would only be missing its effect.
		"everything": auth.NewAccessToken(key, secret).
			SetIdentity("carol").
			SetName("Carol").
			SetKind(livekit.ParticipantInfo_AGENT).
			SetKindDetail(livekit.ParticipantInfo_CLOUD_AGENT, livekit.ParticipantInfo_FORWARDED).
			SetValidFor(10 * time.Minute).
			SetVideoGrant(everyVideoGrant).
			SetSIPGrant(&auth.SIPGrant{Admin: true, Call: true}).
			SetAgentGrant(&auth.AgentGrant{Admin: true, SimulationAdmin: true, DispatchAdmin: true}).
			SetInferenceGrant(&auth.InferenceGrant{Perform: true}).
			SetObservabilityGrant(&auth.ObservabilityGrant{Write: true, ClientWrite: true}).
			SetAgentEndpointGrant(&auth.AgentEndpointGrant{Call: true, AgentName: "support", Deployment: "eu"}).
			SetAgentThreadGrant(&auth.AgentThreadGrant{
				All:       true,
				Scope:     "my-scope",
				ThreadIDs: []string{"thread-1", "thread-2"},
				List:      true,
				Create:    true,
				Write:     true,
				Read:      true,
				Delete:    true,
				SQL:       true,
			}).
			SetAgentDatabaseGrant(&auth.AgentDatabaseGrant{
				DatabaseIDs: []string{"DB_1", "DB_2"},
				Read:        true,
				Write:       true,
				Delete:      true,
				Create:      true,
				List:        true,
			}).
			SetMetadata(`{"tier":"gold"}`).
			SetAttributes(map[string]string{"seat": "3A"}).
			SetSha256("Zm9vYmFy").
			SetRoomPreset("my-preset").
			SetRoomConfig(&livekit.RoomConfiguration{Name: "my-room", EmptyTimeout: 300}),
	}

	out := map[string]string{}
	for name, at := range cases {
		jwt, err := at.ToJWT()
		if err != nil {
			panic(err)
		}
		out[name] = jwt
	}

	encoded, _ := json.MarshalIndent(out, "", "  ")
	fmt.Println(string(encoded))
}
