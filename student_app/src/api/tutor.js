import axios from 'axios';
import { API_URL } from './config';

export const fetchTutorSession = async (chapterId, userId, language = 'mr', mode = 'FULL') => {
    const response = await axios.get(`${API_URL}/get_tutor_session.php`, {
        params: {
            chapter_id: chapterId,
            user_id: userId,
            language,
            mode,
        },
        timeout: 60000, // First-time generation may take 10-20s
    });
    return response.data;
};

export const prefetchTopicAudio = async (topicId) => {
    try {
        const response = await axios.get(`${API_URL}/generate_tutor_topic_audio.php`, {
            params: { topic_id: topicId },
            timeout: 45000,
        });
        return response.data;
    } catch (e) {
        return null;
    }
};

export const sendTutorInteraction = async ({
    userId,
    chapterId,
    topicIndex,
    language = 'mr',
    interactionType = 'doubt',
    audioUri = null,
    text = '',
    studentName = 'Student',
}) => {
    if (audioUri) {
        const formData = new FormData();
        formData.append('user_id', String(userId || 0));
        formData.append('chapter_id', String(chapterId));
        formData.append('topic_index', String(topicIndex));
        formData.append('language', language);
        formData.append('interaction_type', interactionType);
        formData.append('student_name', studentName);

        const ext = audioUri.split('.').pop()?.toLowerCase() || 'm4a';
        const mimeType = ext === 'wav' ? 'audio/wav' : ext === '3gp' ? 'audio/3gpp' : 'audio/mp4';
        formData.append('audio', {
            uri: audioUri,
            name: `student_voice.${ext}`,
            type: mimeType,
        });

        const response = await axios.post(`${API_URL}/tutor_interact.php`, formData, {
            headers: { 'Content-Type': 'multipart/form-data' },
            timeout: 45000,
        });
        return response.data;
    }

    const response = await axios.post(
        `${API_URL}/tutor_interact.php`,
        {
            user_id: userId || 0,
            chapter_id: chapterId,
            topic_index: topicIndex,
            language,
            interaction_type: interactionType,
            text,
            student_name: studentName,
        },
        { timeout: 45000 }
    );
    return response.data;
};

export const saveTutorProgress = async ({
    userId,
    chapterId,
    language = 'mr',
    lastTopicIndex,
    totalTopics,
    completed = false,
}) => {
    try {
        const response = await axios.post(`${API_URL}/save_tutor_progress.php`, {
            user_id: userId,
            chapter_id: chapterId,
            language,
            last_topic_index: lastTopicIndex,
            total_topics: totalTopics,
            completed,
        });
        return response.data;
    } catch (e) {
        return null;
    }
};
